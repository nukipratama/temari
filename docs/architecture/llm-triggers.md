---
title: The LLM surface — everything that calls a model, what starts it, and what it costs
description: The complete inventory of narrators, agent tools and deterministic producers, with the five origins that dispatch them, the seven things that stop them, a proposed verdict per surface, and what the prod rebuild means for spend.
tags: [architecture, ai]
status: living
reviewed: 2026-12-07
code_refs:
  - routes/console.php
  - app/Services/AI/StructuredChatCaller.php
  - app/Services/AI/AnalysisService.php
  - app/Services/AI/AnalysisType.php
  - app/Services/AI/AnalysisOrigin.php
  - app/Services/AI/NarrationOrigin.php
  - app/Http/Middleware/SetDefaultNarrationOrigin.php
  - app/Services/AI/TemariPersona.php
  - app/Listeners/DispatchPostRunAnalysis.php
  - app/Listeners/RebriefOnPlanSettled.php
  - app/Http/Controllers/Api/AnalysisController.php
  - app/Http/Controllers/Api/RunQuestionController.php
  - app/Services/AI/SelfHealer.php
  - app/Actions/AI/RequestTodaysBriefing.php
  - app/Services/Run/Plan/ClampVoiceReader.php
  - app/Services/AI/BackfillAgeGate.php
  - app/Models/AI/TokenUsage.php
  - app/Actions/AI/RecordTokenUsageAction.php
  - app/Services/AI/RuleBased/RuleBasedNarrationFiller.php
  - app/Actions/AI/KickoffMonthlyRecaps.php
  - app/Jobs/AI/KickoffRecapsJob.php
  - app/Actions/AI/SettleEarlyNarrationAction.php
  - tests/Unit/Architecture/LlmInventoryDocTest.php
---

# The LLM surface — everything that calls a model, what starts it, and what it costs

[[ai-pipeline]] explains the machinery a narrated block flows through. This note is the map of
**what exists**: every narrator, every tool it can be handed, every deterministic producer that
computes the numbers it describes, and who starts each call. Read it before adding a narrated
block, before cutting one, and before trying to explain a spend spike.

Every call funnels through one chokepoint —
[`StructuredChatCaller`](../../app/Services/AI/StructuredChatCaller.php). If a code path does
not reach it, it does not cost money. That is enforced, not merely intended:
[`LlmCallBoundaryTest`](../../tests/Unit/Architecture/LlmCallBoundaryTest.php) fails the
structure group if any class outside it builds an OpenAI client, reaches `LlmClient`, or
reaches the `AgentLoop` transport it owns — the three ways a call could be made with no ceiling,
no breaker and no metering row behind it.

**This note is a gate, not a diary.**
[`LlmInventoryDocTest`](../../tests/Unit/Architecture/LlmInventoryDocTest.php) fails the
structure group when a narrator, a concrete agent tool or an `AnalysisType` case exists in code but
not here, *and* when this note names a narrator or tool that no longer exists. Adding a surface
without a row here is a red build.

> 2026-09-10: `AnalysisType::cadence()` and its `AnalysisCadence` enum were removed — they had no
> production callers and were flagged here as a standing trap. Use the origins below.

## The five origins

Origin is a property of the dispatcher, not the narrator: the same `PostRunSpeechNarrator` answers an
ingest cascade, a "Reread" and a self-heal. An authenticated web request gets its origin for free —
[SetDefaultNarrationOrigin](../../app/Http/Middleware/SetDefaultNarrationOrigin.php), appended to
the `web` middleware group, stamps `AnalysisOrigin::User` on every one of them — and a controller
whose origin is not `User` (a webhook, a devtools re-arm) still declares itself explicitly, which
wins because it runs after the middleware default. A job or console command, which never runs
through that middleware, always declares itself with
[`NarrationOrigin::set()`](../../app/Services/AI/NarrationOrigin.php). Either way,
[`AnalysisDispatcher::stamped()`](../../app/Services/AI/AnalysisDispatcher.php) writes the current
[`AnalysisOrigin`](../../app/Services/AI/AnalysisOrigin.php) onto the job it dispatches, and the
job restores it before generating, so the metering row records what started the call rather than
only which narrator answered. A dispatch site that is not an authenticated web request and declares
nothing records `unknown` rather than a guess.

### 1. Scheduled

Derived from [routes/console.php](../../routes/console.php), which is the only authority — a
scheduled command missing from this table is a bug in this table.

Every narration cadence below draws its athletes from
[`RecentlyActiveUsers`](../../app/Actions/AI/RecentlyActiveUsers.php), which reads
`users.last_seen_at`: narration is spent on an athlete who opened the app in the last 7 days, demo
excluded. Plan rows, metrics, compliance and snapshots are deterministic and keep running for
everyone. See [[narration-spends-only-on-active-athletes]].

| when | command | what it dispatches |
|---|---|---|
| daily 00:01 | [`ai:daily-briefing`](../../routes/console.php) | one `BriefingMascotVoice` per active non-demo user — narrates right away even for a first connect whose backlog is still draining ([[history-narrates-on-demand]]) |
| Mon 00:16 | [`ai:weekly-recap`](../../routes/console.php) | `WeeklyRecap`, oldest unfinished link first; `ai:self-heal` usually narrates it at 00:00 |
| Mon 00:21 | [`ai:weekly-profile`](../../routes/console.php) | `ProfileVoice`, keyed by ISO week — every automatic request waits until that athlete's streak is settled through the closed week and not dirty; the athlete's own Reread does not wait |
| daily 06:00 | [`ai:trend-read arc`](../../routes/console.php) | `TrendRead`, discriminator `arc` — the only read left; re-bills only when a week closes, late data lands in a closed week, or the race changed |
| first connect | [`KickoffRecapsJob`](../../app/Jobs/AI/KickoffRecapsJob.php) | the `trend_read` row, so a new account isn't a day behind |
| race set, revised, moved, retired or deleted | [`RefreshTrendReadOnRaceGoalChanged`](../../app/Listeners/RefreshTrendReadOnRaceGoalChanged.php) | the `trend_read` row, only when its fingerprint moved (see below) |
| hourly | [`ai:self-heal`](../../routes/console.php) | recovery only — see origin 4; also the only scheduled path for `MonthlyRecap`, which it narrates from the ingest-staged row once the month closes |
| hourly | [`ai:catch-up`](../../routes/console.php) | creation only — recreates a kickoff row a missed scheduler minute never staged, never dispatches |

**A new athlete's recap kickoff only reaches periods that closed after they connected.**
[`KickoffWeeklyRecaps`](../../app/Actions/AI/KickoffWeeklyRecaps.php) /
[`KickoffMonthlyRecaps`](../../app/Actions/AI/KickoffMonthlyRecaps.php) — the shared implementation
behind `ai:weekly-recap` and `KickoffRecapsJob`'s first-connect kickoff — route a
week or month whose close fell before `StravaConnection.created_at` (read through
[`HydrationBacklog::connectedAt()`](../../app/Services/Run/Ingest/HydrationBacklog.php) /
`connectedAtFor()`, the same anchor [[recap-waits-for-hydration]] and [[history-narrates-on-demand]]
use) to `AnalysisService::requestRuleBased()` alongside the too-old bucket instead of the LLM. A
three-month backfill therefore bills nothing for the roughly twelve weekly and three monthly recaps
it used to narrate on day one for periods Temari never watched. The weekly bucket still waits on
[RecapHydrationReadiness](../../app/Services/AI/RecapHydrationReadiness.php) before that rule-based
fill runs — a pre-connect week's closer reads the snapshot's own `form_status`, so it races the same
ordering problem the LLM path does. The monthly bucket's rule-based fill still bypasses the
hydration wait, unchanged — but a month that closed after connecting and would otherwise get a real
LLM read is staged Pending instead while `HydrationBacklog::monthAwaitsHydration()` (grace-bounded)
holds, and the hourly `ai:self-heal` sweep resumes it once that clears.
The pre-connect test is one classifier,
[`RecapPeriod::weekClosedBeforeConnect()` / `monthClosedBeforeConnect()`](../../app/Services/AI/RecapPeriod.php),
shared by both kickoffs, the self-heal recap sweeps (origin 4) and `NarrateOnReturnJob` (origin 5).
See [[deferred-recap-windowing]] and [[history-narrates-on-demand]].

**`plan:regenerate` calls no model.** The periodizer it runs is deterministic and free, and there
is no season read ([[the-season-has-no-narrated-read]]) or per-day read
([[a-plan-day-has-no-narrated-read]]) for it to request.

**A brand-new account also gets today's briefing on the day it signs up.** `BriefingMascotVoice`
is keyed by the day, and the only thing that used to stage it was the 00:01 kickoff, so an account
created at any other hour met a silent Today card until the next midnight. Two triggers close that,
both through [RequestTodaysBriefing](../../app/Actions/AI/RequestTodaysBriefing.php) and both
reusing `AnalysisService::requestBriefing()`, the same upsert the kickoff and `ai:catch-up` share:

| when | entry point | origin | what it dispatches |
|---|---|---|---|
| the onboarding wizard is submitted | [`RequestTodaysBriefing::atSignup()`](../../app/Actions/AI/RequestTodaysBriefing.php) from [OnboardingController::store](../../app/Http/Controllers/OnboardingController.php) | user | one `BriefingMascotVoice` for today — one mini call per new athlete, never a second row |
| the first-connect backfill lands | [`RequestTodaysBriefing::afterBackfill()`](../../app/Actions/AI/RequestTodaysBriefing.php) from [KickoffRecapsJob](../../app/Jobs/AI/KickoffRecapsJob.php) | ingest | the same row, invalidated, so a briefing narrated against an empty history is re-read once — at most one re-run per athlete per day |

The second exists because a plain request never reads the briefing's fingerprint, which covers only
the day's plan: it leaves a Done row alone, so without `invalidate: true` the first briefing would keep whatever it said
about an account with no runs in it. The demo account reaches neither as an LLM call — both route
through `shouldServeRuleBased()` to the filler, per [[demo-triggers-served-rule-based]].

**Both entry points are held only while there is no history at all yet.** `atSignup()`
fires from the onboarding wizard, before the backfill sync has written a single Activity row, so
there is nothing yet to narrate against. `users.backfilled_at` (stamped by `KickoffRecapsJob`
right before it calls `afterBackfill()`) is null for exactly that window; `RequestTodaysBriefing`
holds on it alone. Once it's set, the briefing narrates right away even if older history is
still hydrating: `AnalysisRowState::markDone()` detects that live, at generation time
([`HydrationBacklog::awaitsOlderHydration()`](../../app/Services/Run/Ingest/HydrationBacklog.php)),
and flags the row for `SettleEarlyNarrationAction`'s one-time replay once that history lands — see
[[history-narrates-on-demand]]. The once-per-day `Cache::add` guard in `afterBackfill()` only runs
*after* the `backfilled_at` check, so a re-run of the connect chain before it's set never spends
the day's one real request; it just re-stages the same idempotent row.

**The Trends read is kicked from the same link, for a different reason.** Its own cron only reaches
athletes who already existed when it last ran, so a Friday signup had no read at all for up to a day,
on exactly the day a new account forms its impression. `KickoffRecapsJob` requests it once the backfill
lands, skipping an athlete whose backfill found no runs; `AnalysisService::request()` is idempotent, so
the cron that comes round later finds it done and bills nothing. The kickoff itself passes no
`invalidate`: a `Done` row it finds here can only mean an earlier first-connect link already created it
moments ago, never that the range's numbers have since moved, so a fingerprint check would only spend a
lookup for no behaviour change. Used to kick all four `trend_read` ranges at once; `30d`/`90d`/`12mo`
retired, then `7d` gave way to `arc` on 2026-11-09.

**A trend read re-bills only when a week closes, when late data lands inside a closed week, or on a race change.**
[`TrendReadFingerprint::forUser()`](../../app/Services/AI/TrendReadFingerprint.php) fingerprints
[`TrendRangeTool`](../../app/Services/AI/Agent/Tools/TrendRangeTool.php)'s `6w` output as of the last
closed Sunday and plan adherence over those six weeks, via
[`MaterialFingerprint::forTrendRead()`](../../app/Services/AI/MaterialFingerprint.php), rounded to
the granularity the narration actually reads at — km to 1 decimal, run counts and every load/fitness/
form figure (TRIMP, CTL, VDOT, monotony, strain) to whole numbers — plus the active race's id,
distance, goal time and date. A run in the week still open never moves it. Three paths check it and
invalidate the stored row only when that digest has moved since
[`AnalyzeTrendReadJob::fingerprintFor()`](../../app/Jobs/AI/AnalyzeTrendReadJob.php) last stamped it:
[`TrendReadCommand`](../../app/Console/Commands/AI/TrendReadCommand.php) at 06:00,
[`RefreshTrendReadOnSnapshotsSettled`](../../app/Listeners/RefreshTrendReadOnSnapshotsSettled.php)
after an ingest's snapshot repair, and
[`RefreshTrendReadOnRaceGoalChanged`](../../app/Listeners/RefreshTrendReadOnRaceGoalChanged.php),
which `RaceGoal`'s model events fire after commit when a race is created, deleted, or its date,
distance, goal time or `completed_at` changes. The race listener is user-origin, so it skips a row
inside the Reread cooldown and opens one when it lands, and it touches only a `Done` read for an
active non-demo athlete with no hydration or snapshot repair pending. `CloseFinishedRacesCommand`
retires a past race with a mass update that fires no model event; the 06:00 check picks that up.
The cadence decides *when* the check runs; the fingerprint only decides whether that tick spends. A row with no stored fingerprint — every row generated before this
landed — counts as **changed**, the opposite of the null-handling `DispatchPostRunAnalysis` uses for
`PostRunSpeech`: each pre-existing Done read refreshes once on its next scheduled run, and the
fingerprint gate takes over from there.

A row with **no** stored fingerprint counts as changed — the inverse of the per-run rule in
`DispatchPostRunAnalysis`, and deliberately so. Only the rule-based paths leave the column null (a
cost-capped or content-filtered day), and those must stay eligible for a real narration rather than
keeping filler forever.

Everything else on the schedule (`strava:sync`, `geo:backfill-locations`, `weather:*`,
`trend:snapshot-daily`, `streak:*`, `demo:daily-refresh`) reaches no model.
`demo:daily-refresh` is worth naming because it looks like it should: it runs under
`AnalysisService::withoutDispatching()`, so the demo account's content is filled deterministically
and spends nothing. See [[demo-user-billing-exclusion]].

`plan:score-compliance` reaches no model either: a settled row marks the plan dirty, and the
reconciliation that follows ([`PlanReconciliationService::drain()`](../../app/Services/Run/Plan/PlanReconciliationService.php))
only regenerates the plan. Both it and `plan:regenerate` are classified as non-billing in the
demo-exclusion tripwire.

### 2. Ingest cascade

[`DispatchPostRunAnalysis::handle()`](../../app/Listeners/DispatchPostRunAnalysis.php) is queued
on `ActivityIngested` and is where most per-run spend originates. In order: the
grouped `PostRunSpeech` (one row since the run insight merged into it) — filled rule-based instead, with no dispatch, when
[`NarrationEligibility::forIngestedRun()`](../../app/Services/AI/NarrationEligibility.php) says demo,
too old, or pre-connect and older than the last 7 days (see *the history gate* below), and staged
`Pending` with every LLM request below skipped (briefing, profile
voice) when the athlete is away from the app, until origin 5 catches them
up — then `BriefingMascotVoice` (invalidated only when the
run is today's, and dispatched 120 s late so a burst of same-day ingests collapses to one regeneration),
then `ProfileVoice` keyed by the current ISO week with `invalidate: false` so it
never re-bills. Both of those two narrate right away even while history their own narrator reads
is still hydrating — a fresh connect's early pass, per [[history-narrates-on-demand]]:
`AnalysisRowState::markDone()` detects it live, at generation time (the briefing on past-you's
bounded reach via [`HydrationBacklog::awaitsOlderHydration()`](../../app/Services/Run/Ingest/HydrationBacklog.php),
anchored on now rather than the ingested run's own date; the profile voice on the whole backlog via
[`HydrationBacklog::awaitsFullHydration()`](../../app/Services/Run/Ingest/HydrationBacklog.php),
since it reads lifetime stats and the full PR table), withholds load/form data from the narrator's
tools, and flags the row for `SettleEarlyNarrationAction`'s one-time replay once that history
lands. Both conditions are bounded by the same `ai.recap_hydration_grace_hours` window as the
history gate below, so a long-connected athlete sees no change. `WeeklyRecap` and
`MonthlyRecap` rows are **staged `Pending` and not narrated here** — the scheduled commands above
narrate them once the window closes, which is why a pending recap row is not a backlog. See
[[deferred-recap-windowing]].

**A plan that moves today re-briefs it.** A late run from earlier in the week, the daily grading, a
deleted run or a replan can change today's session or km after the briefing was written, and Home
prints both figures side by side. `Periodizer` fires
[`PlanSettled`](../../app/Events/PlanSettled.php) after every regeneration and reconciliation, and
[`RebriefOnPlanSettled`](../../app/Listeners/RebriefOnPlanSettled.php) (debounced 60 s per athlete)
re-requests today's `BriefingMascotVoice` through `AnalysisService::rebriefAfterPlanEdit()`, only
when [`BriefingFingerprint`](../../app/Services/AI/BriefingFingerprint.php) (the session type and km
Home shows) differs from the one stamped when it was narrated. A rule-based briefing is left as it
is, including one that replaced a narrated briefing and still carries its stamp, as is one still
waiting for the early-pass replay, and one whose day the plan no longer covers. Taking or undoing
an override fires nothing ([[an-athlete-can-override-an-eased-quality-session]]), and neither does a
recalibration after a zone change, which spends no LLM tokens ([[plan-periodizer]]).

### 3. User-initiated

- [`AnalysisController::trigger()`](../../app/Http/Controllers/Api/AnalysisController.php) — the
  per-block "Reread". Gated in a fixed order: ownership, an open recap window, cooldown, then
  [`NarrationEligibility::forManualTrigger()`](../../app/Services/AI/NarrationEligibility.php) (demo,
  backfill age, unfinished history hydration), paused generation, then chain resumption. Each gate is described under
  *What stops a call*.
- [`RunQuestionController::store()`](../../app/Http/Controllers/Api/RunQuestionController.php) —
  the scoped run Q&A. **The one AI surface that is not an `Analysis` row**: one run holds many
  questions, which `(subject, type, discriminator)` cannot key, so it persists `RunQuestion` rows
  instead. It still goes through `StructuredChatCaller`, so persona, budget, retries and metering are
  unchanged. A per-run daily cap refuses the eleventh question on one run before anything could
  dispatch. See [[scoped-run-qa-not-an-analysis-row]] and [[run-qa-is-a-conversation-about-one-run]].
- **`PlanController::update`, on a make-up move** — once the lock is released,
  [`RenarrateAfterMakeUp`](../../app/Actions/AI/RenarrateAfterMakeUp.php), called by the controller right after `MakeUpService::notify()`, re-requests the runs on both the made-up
  day and the day it emptied (`post_run_speech`) with
  `invalidate: true`, and re-requests
  today's `briefing_mascot_voice` through `AnalysisService::rebriefAfterPlanEdit()` when the make-up
  lands on today or takes today's session away. The demo athlete never reaches this route:
  `block-demo-writes` refuses the edit. See
  [[a-make-up-is-graded-against-the-moved-session]].
- **`PlanController::update`, on a plain move onto or off today**: re-requests today's
  `briefing_mascot_voice` through `AnalysisService::rebriefAfterPlanEdit()`, with `invalidate: true`,
  so the briefing follows the move. Only a user-started narration of the briefing (a Reread, or an
  earlier plan-edit re-brief) opens its cooldown (`Analysis::cooldownRemaining()`); inside it, a move
  onto or off today, plain or make-up, keeps the current briefing and bills nothing, so it can
  describe the old day until a Reread, a run or a later move re-narrates it. The 00:01 briefing and
  every other system narration open no cooldown, so a move right after one still re-briefs, at most
  one extra narration per move. The demo athlete never reaches this route either.
- **`PlanController::update`, on a skip or restore of today**: a skip requests nothing and leaves
  the stored briefing as it was. A restore requests today's `briefing_mascot_voice` once, without
  `invalidate`, so it narrates only when today has no briefing yet; a narrated one shows again
  unchanged. The demo athlete never reaches this route either. **No trigger generates a briefing for a skipped day:**
  [`AnalysisDispatcher`](../../app/Services/AI/AnalysisDispatcher.php)'s `dispatchRow()` hands back the
  existing row untouched, staging none, when the athlete's session on the briefing's date is skipped,
  before any pause check or cost-ceiling fill, so the kickoff, post-run, catch-up, self-heal and
  Reread paths all pass it by. `SelfHealer` leaves a stalled briefing on a skipped day out of its
  earliest-row pick, so it never blocks a later one. `briefing:morning-push` leaves an athlete whose today is skipped alone.

### 4. Recovery

[`SelfHealer::run()`](../../app/Services/AI/SelfHealer.php), hourly: reverts rows stuck in
flight, then resumes the earliest stalled link per user per family. **Every dispatch is
`invalidate: false`**, so recovery never re-bills content that already exists, and every sweep
covers only [`RecentlyActiveUsers`](../../app/Actions/AI/RecentlyActiveUsers.php), so demo and
athletes away from the app are excluded. A stalled weekly or monthly recap link that is past the
backfill age cutoff, or whose period closed before the athlete connected, is filled with
`requestRuleBased()` instead of being resumed, so recovery never bills the LLM for history Temari
never watched; a too-old or pre-connect weekly link still waits for its week to finish hydrating
first, as the kickoffs do. Failed rows are bounded by
[`MAX_SELF_HEAL_ATTEMPTS`](../../app/Models/AI/Analysis.php) and then dead-letter to
`/devtools/narration` for a manual re-arm, which is itself a recovery-origin dispatch. See
[[bounded-self-heal-and-dead-letter]]. On the sweep that sees a non-ceiling pause lift,
[`SelfHealer::retryFailedDuringPause()`](../../app/Services/AI/SelfHealer.php) first gives every
active athlete's block that failed from one sweep before the pause began one more attempt; see
[[failed-during-a-pause-retried-once-on-resume]]. While tokengate's budget pause is the only stop,
the sweep first sends one `budget_probe` call through
[`SelfHealer::probeGatewayBudget()`](../../app/Services/AI/SelfHealer.php), metered under the
recovery origin, and any answer from tokengate but another refusal lifts the pause (a probe that never
reaches tokengate leaves it tripped)
([[gateway-budget-is-the-app-wide-cap]]).

### 5. Return

[`StampLastSeen`](../../app/Http/Middleware/StampLastSeen.php) queues
[`NarrateOnReturnJob`](../../app/Jobs/AI/NarrateOnReturnJob.php) on an athlete's first visit after
the 7-day window lapsed (not for an account younger than the window). It sends the last 7 days of
pending runs and the latest closed week's and month's recaps to the LLM with
`invalidate: false`, and fills anything older still `Pending` rule-based, as
well as a latest closed month that ended before the athlete connected. An older week waits on
[RecapHydrationReadiness](../../app/Services/AI/RecapHydrationReadiness.php) before that fill. The
origin is `return`, and `AnalysisRowState::markDone()` sends no notification for it. See
[[narration-spends-only-on-active-athletes]].

## The nine surfaces

Eight [`AnalysisType`](../../app/Services/AI/AnalysisType.php) cases plus the scoped run Q&A, which
is not an Analysis row. Every case but the retired `run_insight` and the rule-based `plan_clamp_voice` is dispatched by at least one origin
above, and every case is rendered somewhere a user can see — both directions matter, and only one of
them used to be checked.

| type | narrator | subject · discriminator | origin | renders |
|---|---|---|---|---|
| `briefing_mascot_voice` | `BriefingMascotVoiceNarrator` | synthetic user+day · `Y-m-d` | scheduled + ingest + signup + Plan page | `TodaySession` on Home |
| `post_run_speech` | `PostRunSpeechNarrator` | `Activity` · none | ingest (grouped) | `RunLenses`, "What temari says": headline, story and claims; its caption prints only on temari's line sticker and goes with a shared link |
| `run_insight` | none, retired 2026-11-09 (see *Retired surfaces*) | `Activity` · none | never dispatched | `RunLenses`, "What stood out" on an old run whose speech is still plain |
| `weekly_recap` | `WeeklyRecapNarrator` | `WeeklySnapshot` · none | staged at ingest, narrated Mon | `WeekSection` and `CalendarWeekRow` |
| `monthly_recap` | `MonthlyRecapNarrator` | synthetic user+month · `Y-m` | staged at ingest, narrated 1st | calendar month card |
| `profile_voice` | `ProfileVoiceNarrator` | synthetic user · ISO week | scheduled + ingest | `ProfileVoiceCard` |
| `trend_read` | `TrendReadNarrator` | synthetic user+read · `arc` | scheduled + ingest + race change | `TrendsHero`: headline, with the story behind `read more` |
| `plan_clamp_voice` | none, rule-based on read (see *Retired surfaces*) | synthetic user+day · `Y-m-d` | never dispatched | an eased day's voice before credit, or an unrecorded step-down, on both surfaces |
| *(not an Analysis row)* | `RunQuestionNarrator` | `RunQuestion` rows per activity | user | `AskAboutRun` on the run page |

## What stops a call

Seven mechanisms, and they do **not** behave alike. The first three are interchangeable; the fourth
is the one people misremember.

| stop | row ends up | costs | self-heal resumes it |
|---|---|---|---|
| `AiEnabled` off | `Pending` | no | yes |
| Gateway unconfigured | `Pending` (dispatch skipped) | no | yes |
| config circuit breaker | `Pending` | no | yes |
| **daily cost ceiling** | **`Done`, rule-based** | no | **no — clears on the clock** |

All three pauses resolve through
[`blockingReason()`](../../app/Services/AI/NarrationGate.php), and an in-flight job reverts
its rows via [`haltForPausedGeneration()`](../../app/Jobs/AI/AnalyzeBaseJob.php) without burning
an attempt.

**The cost ceiling is the exception in three ways.** It does not pause: a `pending` row is filled
from the rule-based filler and marked `Done` by
[`degradeToRuleBased()`](../../app/Services/AI/AnalysisRowState.php), so a capped day is not a
day of empty blocks. A `Failed` row is explicitly excluded and stays failed, keeping its dead-letter
visibility. And a *manual* trigger past the ceiling is refused with a 409 rather than degraded,
because [`generationPaused()`](../../app/Services/AI/NarrationGate.php) asks with the budget
included while auto-dispatch asks without it. Two spend stops reach that behaviour through the same
path — the per-athlete slice, and the pause tokengate's spent key budget trips, which gates callers
holding no athlete at all and lifts on an hourly probe ([[gateway-budget-is-the-app-wide-cap]]). See
[[cost-ceiling-degrades-to-rule-based]] and [[cost-ceiling-answers-run-questions-rule-based]].

Three more limits:

- **Demo exclusion.** [`notDemo()`](../../app/Models/User.php) filters the AI kickoff commands
  and every `SelfHealer` sweep, and
  [`shouldServeRuleBased()`](../../app/Services/AI/NarrationGate.php) serves a demo user's
  manual trigger from the filler *before* any pause check — so the public demo spends nothing while
  still feeling live. [AnalysisDispatcher](../../app/Services/AI/AnalysisDispatcher.php) asks it again
  inside every row and group dispatch, so a demo-owned row reaching dispatch from any caller is
  filled rule-based rather than queued (refilling a Done row only when the trigger invalidates). See [[demo-triggers-served-rule-based]].
- **The backfill age gate**, [84 days](../../config/ai.php). The only limit that gates automatic
  dispatch *and* manual triggers: [`isTooOld()`](../../app/Services/AI/BackfillAgeGate.php) for
  the ingest fan-out, [`blocksManualTrigger()`](../../app/Services/AI/BackfillAgeGate.php) for
  the button. It is exhaustive per type — chained and recap types are exempt, because they resume a
  chain rather than narrate old material. See [[twelve-week-narration-cutoff]].
- **The history gate.** A run that started before the athlete's Strava connect is history. Inside
  the last [`RecentlyActiveUsers::ACTIVE_WINDOW_DAYS`](../../app/Actions/AI/RecentlyActiveUsers.php)
  (7) days it still narrates automatically on ingest, so a day-one backfill's cost is bounded and
  identical whatever depth of history it imports — deliberately, not as a degradation. Older history
  is filled rule-based on ingest and narrated by a model only when the athlete asks for it on that
  run's page, and only once every older run inside the backfill window has hydrated —
  [`HistoryNarrationGate`](../../app/Services/AI/HistoryNarrationGate.php), which refuses the
  trigger with 409 until then. See [[history-narrates-on-demand]].
- **Cooldown and idempotency are two different defences for the same goal.** The
  [900s cooldown](../../app/Support/Cooldown.php) stops a human clicking twice, at the
  controller, before a job exists. `AnalysisRowState::markDone()` opens it only for a narration whose
  origin is `user`, so a system narration (scheduled, ingest, recovery, replay, return) leaves
  Reread available at once: at most one extra click-driven narration per system narration, still
  under the per-user rate limit and the daily ceiling. The `Done` check at the top of
  [`AnalyzeRowJob::handle()`](../../app/Jobs/AI/AnalyzeRowJob.php) stops a UI trigger and a
  Horizon retry racing into a double bill.

Three further ceilings bound a call rather than stopping it: a per-user trigger rate limit of 8/min,
a run-question limit of 4/min, and a per-run agent budget of 8 steps / 30k tokens — all in
[config/ai.php](../../config/ai.php).

## Cost shape

**A narrator holding tools is an agent run**: a multi-turn loop, and each turn re-sends the
whole prefix. That single fact drives everything below. The reads nearly every run takes are handed
over in the context instead, so a narrator with no tools left is a single request
([[always-called-reads-are-handed-over]]).

| narrator | tools | handed over | max steps | max output | temp | tier key |
|---|---|---|---|---|---|---|
| `RunQuestionNarrator` | up to 12 | 0 | default (10) | 1200 | 0.7 | `run_question` |
| `PostRunSpeechNarrator` | 8 | 6 | default (10) | 3500 | 0.8 | `post_run_speech` |
| `BriefingMascotVoiceNarrator` | 0 | 5 | one request | 1800 | 0.8 | `briefing_mascot_voice` |
| `ProfileVoiceNarrator` | 1 | 4 | default (10) | 1800 | 0.75 | `profile_voice` |
| `WeeklyRecapNarrator` | 0 | 5 | one request | 2500 | 0.7 | `weekly_recap` |
| `MonthlyRecapNarrator` | 5 | 0 | default (10) | 2500 | 0.7 | `monthly_recap` |
| `TrendReadNarrator` | 0 | 2, or 3 with a race | one request | 2500 | 0.7 | `trend_read` |

Every kind has an explicit `llm.narrators.*` entry naming its `smart` or `fast` tier, with no
default and no env override; an unmapped kind throws ([[narrator-tiers-are-reviewed-config]]).

**Read the step budget as a ceiling, not as consumption.** A one-tool narrator spends about two
turns whatever its budget says, so a tighter number bounds a runaway loop rather than lowering a
normal bill. What actually drives spend is how often a surface is dispatched and whether it
re-bills, which is why the ranking below is led by cadence and not by toolbox size. A budget is only
worth declaring where it both covers `2 * (tools + 1)` — one full read pass plus the content-filter
retry's replay — and lands below the global default; `NarratorsCoverageTest` enforces exactly that.

**The persona is the largest single block of input.**
[`TemariPersona::systemPrompt()`](../../app/Services/AI/TemariPersona.php) is 15,975 characters,
roughly **4,000 tokens**, and `StructuredChatCaller` prepends it to *every* turn of *every* run. What
makes that affordable is the cache: `prompt_cache_key` is set to the narrator's `kind`, never the
user, so the persona plus that narrator's prompt and tool schemas form one prefix shared by every
caller of that kind. Measured on prod before the prices were filled in, 43-62% of input on multi-step
calls already arrived cached, billed at a tenth of the input rate. Keying the cache per user would
shard that prefix across the user base and make the hit rate worse — see the comment on
`prompt_cache_key` before changing it.

## The agent toolbox

Every tool takes **no arguments**. Each is bound to its subject at PHP construction time — an
activity, a user, or a specific model row — so no phrasing of a question or a narration can redirect
a tool at someone else's data. There is no central registry: each narrator assembles its own list
inline, in its `toolbox()` for the tools it offers and in its `context()` for the reads it hands
over through `AgentToolbox::readings()`.

### Bound to one run (`ActivityTool`)

| tool · `name()` | what it hands the model | who computed it |
|---|---|---|
| `RunSummaryTool` · `get_run_summary` | `started_at_local`, `distance_km`, `elapsed_time_sec`, `elapsed_time_formatted`, `pace_sec_per_km`, `pace_formatted`, `avg_hr`, `max_hr`, `avg_cadence_spm`, `cadence_drop` (`{spm, relation}`, no bare sign) | `ActivityNarrationContext`, `PaceCalculator`; cadence drop from the stored `stream_summary` |
| `KmSplitsTool` · `get_km_splits` | `per_km` (sampled rows), `omitted_km`, `fastest_km`, `slowest_km`, `finish_partial`, `negative_split`, `pace_consistency` | stored `stream_summary` via `StreamSummary`; label from `PaceConsistency` |
| `LapsTool` · `get_laps` | `lap_count`, `laps`, `fastest_lap`, `slowest_lap`, `rep_count`, `recovery_sec`, `pause_count`, `paused_laps` | `StreamSummary::laps()`, `KmSplitBuilder`, `PaceCalculator`, `IntervalDetector` |
| `HrZonesTool` · `get_hr_zones` | `zone_pct`, `time_in_zone_min`, `trimp`, `hr_drift` (`{bpm, relation}`, no bare sign), `intensity_label` | stored `stream_summary` via `StreamSummary`; the label thresholds in-tool |
| `TerrainTool` · `get_terrain` | `elevation_gain_m`, `max_grade` (`{pct, relation}`, no bare sign), `gap_pace` | stored detail attributes and `stream_summary` |
| `WeatherTool` · `get_weather` | `weather_temp_c`, `weather_humidity_pct`, `ran_hot`, `weather_rain`, `weather_rain_source`, `weather_wind_speed_kmh`, `weather_wind_gust_kmh`, `weather_wind_direction_deg` | `ActivityNarrationContext` over the stored weather snapshot; `ran_hot` from `ActivityDetail::ranHot()` |
| `EffortContextTool` · `get_effort_context` | `session_intent`, `relative_effort`, `decoupling` (`{pct, relation}`, no bare sign) | `SessionIntent` (fed the day's settled planned type by `PlannedSessionTypes::forRun()`), `RelativeEffort`; decoupling from `stream_summary`, relation via `DecouplingBands::relationFor()` |
| `PerceivedEffortTool` · `get_perceived_effort` | `score`, and when a plan covered the day `session_type`, `target` (`{low, high}`) and `relation` (below/within/above, no signed gap) | `activity_details.perceived_effort`; `PlannedSessionTypes::forRun()` into `SessionType::perceivedEffortTarget()` |
| `PersonalRecordsTool` · `get_personal_records` | `personal_records`: list of `{category, value_sec}` | stored `PersonalRecord` rows, written by `PersonalRecords` |

### Bound to a user and an as-of date (`UserTool`)

| tool · `name()` | what it hands the model | who computed it |
|---|---|---|
| `WeekStateTool` · `get_week_state` | `this_week_runs`, `last_week_runs`, `this_week_km`, `last_week_km`, `recovery_hours`, `ran_today`, `days_since_last_run`, `form_status`, `time_bucket`, `consecutive_weeks_active`, `fitness_trend`, `volume_ramp` (`{pct, relation}`, no bare sign), `readiness_ceiling`, `build_nudge` | `BriefingContext` over `TrainingLoad`, `RecoveryWindow` and `Readiness` |
| `TrainingLoadTool` · `get_training_load` | `training_load`: `acute_7d`, `chronic_42d`, `load_balance` (fresh, steady or heavy; no bare sign) | `TrainingLoad::summary()` |
| `TrainingPacesTool` · `get_training_paces` | `easy_pace_sec`, `marathon_pace_sec`, `threshold_pace_sec`, `interval_pace_sec` | `VdotEstimator` into `TrainingPaceCalculator` |
| `RecentBaselineTool` · `get_recent_baseline` | `recent_baseline_28d`: rolling pace / HR averages (the pace also as `avg_pace_formatted`, the form to quote), plus `avg_decoupling` from version 2 measured steady segments (`{pct, relation}`, no bare sign) | `ResolveRunBaselineAction` |
| `RecentRunsTool` · `get_recent_runs` | `recent_runs`: up to 5 × `{mood, km, intensity, oneline}` | `VerdictNarrator::recent()` |
| `LifetimeStatsTool` · `get_lifetime_stats` | `name`, `total_runs`, `total_km`, `longest_run_km`, `months_running`, `pr_count`, `weekly_streak`, `favorite_time` (over the last 90 days), `strava_connected`, `form_status` | `LifetimeStats`, `WeeklySnapshot::consecutiveWeekStreak()` / `::latestFormStatus()` |
| `PersonaMixTool` · `get_persona_mix` | `lookback_weeks`, `total_runs`, `persona_mix`, `persona_mix_recent`, `persona_mix_earlier`, `form_status` | `MoodMix`, `WeeklySnapshot::latestFormStatus()` |
| `ProgressionSignalTool` · `get_progression_signal` | `progression_signal`: `{label, relation, delta_sec, delta_formatted}` (relation is the only direction; `delta_sec` is unsigned) | `ProgressionSeriesBuilder` progress figure over `PersonalRecord` rows |

### Bound to one specific row (`NoArgumentTool`)

| tool · `name()` | what it hands the model | who computed it |
|---|---|---|
| `WeekTotalsTool` · `get_week_totals` | `week_ending`, `runs`, `distance_km`, `pace_sec_per_km`, `weekly_trimp`, `ctl_42d`, `atl_7d`, `load_balance` (fresh, steady or heavy; no bare sign), `monotony`, `strain`, `avg_decoupling` from the separate version 2 weekly aggregate (`{pct, relation}`, no bare sign), plus the previous week's `prev_runs`, `prev_distance_km`, `prev_pace_sec_per_km` (null when that week has no runs) | stored `WeeklySnapshot` rows, written by `WeeklyAggregator`; pace via `PaceCalculator`, leaving out a run `ActivityDetail::isTooShortToNarrate` flags; relation via `DecouplingBands::relationFor()` |
| `MonthTotalsTool` · `get_month_totals` | `month`, `total_runs`, `total_distance_km`, `longest_run_km`, `pr_count`, `pace_sec_per_km`, `pace_formatted`, `weekly_distance_km`, `mood_mix`, `long_term_load` (`ctl_start`, `ctl_end`, `load_balance_end`), plus the previous calendar month's `prev_runs`, `prev_distance_km`, `prev_pace_sec_per_km`, `prev_pace_formatted` (null when that month has no runs) | the analysed runs `PeriodRunsTool::detailsBetween()` counts, so it agrees with `get_month_runs` except for the runs `ActivityDetail::isTooShortToNarrate` flags, which only the pace also leaves out; `DistanceFormatter`, `PaceCalculator`, `MoodMix`, stored `WeeklySnapshot` rows |
| `TrendRangeTool` · `get_trend_range_totals` | `range`, `current` and `comparison` (`runs`, `distance_km`, `trimp_total`), `ctl_start`, `ctl_end`, `vdot_start`, `vdot_end`, `avg_monotony`, `avg_strain`, read as of an optional date (today by default; the weekly recap passes its `week_ending`) | `TrainingLoad::ctlTrend()` / `::strainMonotonyTrend()`, `TrendDailySnapshot` |
| `WeekRunsTool` · `get_week_runs` | `week_start`, `week_ending`, `runs[]` of `day`, `date`, `name`, `km`, `moving_time`, `pace_formatted`, `avg_hr`, `mood`, `intensity`, `planned` (`{session_type, grade}` or null) and `read`, oldest first, bounded to the snapshot's Monday to Sunday, leaving out a run `ActivityDetail::isTooShortToNarrate` flags | `ActivityDetail` rows the snapshot counts; `VerdictNarrator::between()` for mood, intensity and the one-line read; `PlannedSession` by date with `EffectiveSession::settledTypeOf()` |
| `MonthRunsTool` · `get_month_runs` | `month_start`, `month_ending`, `runs[]` of `day`, `date`, `name`, `km`, `moving_time`, `pace_formatted`, `avg_hr`, `mood`, `intensity`, `planned` (`{session_type, grade}` or null) and `read`, oldest first, bounded to the first to last day of the calendar month, leaving out a run `ActivityDetail::isTooShortToNarrate` flags | `ActivityDetail` rows a recap counts; `VerdictNarrator::between()` for mood, intensity and the one-line read; `PlannedSession` by date with `EffectiveSession::settledTypeOf()` |
| `WeekRecordsTool` · `get_week_records` | `personal_records[]` of `category`, `value_sec`, `value_formatted`, `day`, `date`: the standing records a run that week set | `PersonalRecord` rows whose run falls in the week, formatted by `PersonalRecordsTool::entry()` |
| `MonthRecordsTool` · `get_month_records` | `personal_records[]` of `category`, `value_sec`, `value_formatted`, `day`, `date`: the standing records a run that month set | `PersonalRecord` rows whose run falls in the month, formatted by `PersonalRecordsTool::entry()` |
| `PlanContextTool` · `get_planned_sessions` | `days[]` of `date`, `session_type`, `phase`, `distance_km`, `target_pace_sec`, `skipped`, `status`, `compliance_score`, `ran_anyway`, `overridden`, `intent` and `intent_detail` (the stored verdict worded by `IntentOutcome::outcome()` and `::detail()`); on a race day or a time-trial day shown as written also `pacing_plan` (`PlanRenderer::pacingPlanForNarration()`, which `PostRunSpeechNarrator::context()` also hands the post-run speech up front: `strategy`, `spread_pct` unless even, `first_km_pace`, `last_km_pace`, `km_paces`, no signed number); `this_run_km` and `runs_that_day` when the tool is bound to one run that shared its day with others | `PlannedSession` rows over the bound span; `RaceGoal` rows dated inside the span, read in one query only when the span holds a race day, for a race day's goal pace as `target_pace_sec` and its `pacing_plan` (`PlanRenderer::pacingPlanForNarration()`, [[race-day-runs-the-goal-time]]), a time-trial day's coming from its row's `pacing_position`; `PlanAdaptation::$override_date` for `overridden`, moved to the emptied day's `made_up_on` when that session was made up; `SegmentGenerator::coreKmFor()` for days `ComplianceScorer` has not yet written `prescribed_km` on; `VdotEstimator` into `TrainingPaceCalculator` for the pace |
| `GetThreadTool` · `get_thread` | `thread`: up to 6 × `{question, answer}`, this run's earlier settled exchanges, oldest first, without the question being answered | stored `RunQuestion` rows for the bound activity and its owner |
| `PlanAdherenceTool` · `get_plan_adherence` | `from`, `through`, `prescribed`, `done`, `partial`, `missed`, `overreached`, `excused`, `ran_anyway`, `mean_compliance` | `PlannedSession` rows up to the as-of date, counted by `PlannedSessionStatus`; a null `from` means the athlete's whole history |
| `RaceOutlookTool` · `get_race_outlook` | `distance_km`, `race_date`, `days_to_race`, `weeks_to_race`, `target_time`, `supported_time`, `ambition` (on_track, ambitious, unsupported, low_evidence or unknown), `gap` (`{pct, relation}`: target_faster, target_slower or level; no bare sign), `evidence_confidence`, `support_trend` (`{since, from, to, relation}`: faster, slower or flat), `dedicated_preparation` | `RacePresenter::present()` (the ambition `/race` and `/trends` show) and `SupportedTimeHistory::for()` (the points `SupportedOverTime` draws) |

**Which narrator carries which toolbox,** and which reads it hands over in its context instead:

| narrator | tools | handed over |
|---|---|---|
| `RunQuestionNarrator` | `RunSummaryTool`, `GetThreadTool`, `TrainingLoadTool`, `RecentBaselineTool`, `TrainingPacesTool`, `PlanContextTool` always; `KmSplitsTool`, `LapsTool`, `HrZonesTool`, `TerrainTool`, `WeatherTool`, `EffortContextTool` only once the run is `Detailed` | none |
| `PostRunSpeechNarrator` | `LapsTool`, `TerrainTool`, `TrainingLoadTool`, `TrainingPacesTool`, `PlanContextTool`, `PerceivedEffortTool`, `PersonalRecordsTool`, `WeekStateTool` | `RunSummaryTool`, `KmSplitsTool`, `HrZonesTool`, `WeatherTool`, `EffortContextTool`, `RecentBaselineTool` |
| `BriefingMascotVoiceNarrator` | none | `WeekStateTool`, `RecentRunsTool`, `TrainingLoadTool`, `RecentBaselineTool`, `PlanContextTool` |
| `ProfileVoiceNarrator` | `TrainingPacesTool` | `LifetimeStatsTool`, `PersonaMixTool`, `ProgressionSignalTool`, `PlanAdherenceTool` |
| `WeeklyRecapNarrator` | none | `WeekTotalsTool`, `WeekRunsTool`, `PlanContextTool`, `WeekRecordsTool`, `TrendRangeTool` (`6w`) |
| `MonthlyRecapNarrator` | `MonthTotalsTool`, `MonthRunsTool`, `PlanContextTool`, `MonthRecordsTool`, `TrendRangeTool` (`6w`) | none |
| `TrendReadNarrator` | none | `TrendRangeTool` (`6w`, as of last Sunday), `PlanAdherenceTool` over those six weeks; with an active race, `RaceOutlookTool` too and adherence across the build from its season's start |

Every one of the 28 tools is used by at least one narrator; none is orphaned.

## The deterministic half

The invariant this app is built on: **the LLM owns voice, rules own every number.** A narrator never
computes; it is handed numbers a deterministic class produced and asked to say something true about
them. That is why plan narration is voice-only ([[plan-periodizer]]) and why the rule-based filler
can stand in for any narrator without the page changing shape.

The classes above are the whole boundary — what a tool returns is exactly what the model is told.
Everything else under `app/Services/Run/Metrics/`, `app/Services/Run/Plan/` and
`app/Services/Gamification/` computes state the model never sees directly.

[`RuleBasedNarrationFiller`](../../app/Services/AI/RuleBased/RuleBasedNarrationFiller.php) is the
deterministic twin: an exhaustive `match` with no `default` covering every `AnalysisType`, so a new
case cannot ship without a fallback. The run Q&A has its own, `RuleBasedRunAnswer`. Both are what a
capped day, an unconfigured environment and the public demo actually render, which is why a
screenshot alone can never tell you whether a model produced a given line.

## Verdicts

Three-way, and **proposed, not ruled** — the reasoning is here so the call can be argued with. A
"keep" or "right-size" is recorded in this table; a cut gets a dated ADR in `docs/decisions/`.

| surface | verdict | why |
|---|---|---|
| `briefing_mascot_voice` | earns it | Synthesises five reads into one plain-language morning line. Nothing deterministic produces that. |
| `post_run_speech` | earns it | The persona's reaction to a run is the product, and since it absorbed the run insight it also finds the non-obvious thing in the run and backs it with anchored claims. The most expensive call in the app — 8 tools and 6 handed-over reads, 3500 output tokens — but one call where there were two, and the input dominates its cost. |
| `run_insight` | retired | Merged into `post_run_speech` on 2026-11-09; see *Retired surfaces*. |
| `weekly_recap` | earns it | Chained, reads a real snapshot. Five reads since the headline + story redesign, all handed over in the context, so it is one request with no tools. |
| `monthly_recap` | earns it | The weekly's shape over a month, but its five reads stay tools, so it takes the default step budget (`2 * (5 + 1)` already exceeds it). |
| `profile_voice` | earns it | Once a week, four reads, genuinely synthetic. |
| `trend_read` | earns it | 2 reads, or 3 with a race, all handed over in the context, so one request with no tools; at most one call per active athlete per closed week plus one per race change, since the fingerprint covers closed weeks only. |
| run Q&A | earns it | A free-form question about one run is exactly what rules cannot answer. |
| `TemariPersona` | earns it | ~4,000 tokens on every turn, but it *is* the product, and the per-kind prompt cache already serves roughly half of it at a tenth of the rate. The largest available lever, and the last one to reach for. |

**Tool shortlist** — flagged rather than ruled, since only a handful are worth acting on:

- `PlanContextTool` is the one plan read bound to a *span* rather than a row, so a narrator with no
  `PlannedSession` in hand can still say what was prescribed. The two per-run narrators bind it to
  a single day, the date of the run they are describing; the weekly and monthly recaps bind it to
  their own window.
- `PlanAdherenceTool` is its aggregate counterpart, and the split is about payload shape rather
  than preference. `PlanContextTool` returns one entry per prescribed day (~178 bytes each), which
  is right for a week or a month and wrong for a range measured in quarters — the trend read used
  to cover ranges up to 12 months before `30d`/`90d`/`12mo` retired, and would have carried
  ~365 entries at that span. The trend read and the profile voice ask about a shape, so they get
  counts, which are the same size at any span.
- `PostRunSpeechNarrator`'s user-level reads (training load, recent baseline, training paces and
  week state) are the ones to question first if its toolbox is narrowed.

**Cost ranking**, order only, from a structural proxy (tools × step budget × output cap × calls per
active user per week). It ranks surfaces against each other; it is not a dollar figure:

`post_run_speech` › `briefing_mascot_voice` › run Q&A ›
`profile_voice` › `trend_read` › `weekly_recap` › `monthly_recap`

## Retired surfaces

**`card_flavor`** (cut 2026-12-14, [[the-card-has-no-narrated-flavor]]). The card's one-line
flavor was requested on every ingest, but once the share one-liner and the share-sheet caption moved
to the post-run speech headline, nothing displayed it. The enum case, `CardFlavorNarrator`,
`AnalyzeCardFlavorJob`, its `CardIdentityTool`, the authorizer, eligibility, age-gate, early-pass,
self-heal and rule-based arms, the routing key, the demo fill and every request site (ingest, a
make-up, the return job and the early-pass settle) are all gone. A migration deleted the stored
rows and the `narration` flags on them; `ai_token_usages` keeps their cost history.

**`run_insight`** (merged into `post_run_speech` 2026-11-09, #2428). The run page drew two
narrations blind to each other: a thin story and 1-3 independent claims. `PostRunSpeechNarrator`
now writes both in one call, a headline, a story and the claims, with the union of the two
toolboxes. `RunInsightNarrator`, its `AZURE_OPENAI_RUN_INSIGHT_DEPLOYMENT` routing key and every
path that created or narrated a row (ingest, chain resume, self-heal, early-narration settle,
the pause-lift retry, `ai:recover`, devtools re-arm and replay, the trigger endpoint, the rule-based
arm, the demo's rule-based backfill and the `narration:eval` fixtures) are gone. Unlike the cuts below, the enum case stays and its rows stay
readable, since an old run whose speech is still plain renders its "What stood out" block from
them; no migration touches them.

**`plan_clamp_voice`** (LLM call retired 2026-12-07, #2608). Every stored line was the same
template, "easy today, replacing {session} because you already ran today[ and had a demanding
session within 24h]", which the clamp's reason codes already say. `PlanClampVoiceNarrator`,
`AnalyzePlanClampVoiceJob`, `ClampVoiceRequester`, `MaterialFingerprint::forClamp()`, the self-heal
resume and past-day retirement sweeps, the `plan_clamp_voice` tier and the trigger endpoint's
acceptance of the type are gone. `ClampVoiceReader` now builds the line on every read from the day's
`ClampNarrationContext` through `ReadinessClamp::clampLine()`, so no row is created
and nothing is metered. Like `run_insight`, the enum case stays: `jobClass()` throws, and the rows
that finished stay in place. A migration deleted the unfinished ones and the `narration` flags on
them; `ai_token_usages` keeps their cost history.

**`plan_season_voice`** (cut 2026-10-13, [[the-season-has-no-narrated-read]]). The season
header's "Temari's take" was judged not worth its place under the phase bar or its LLM spend. The
enum case, `PlanSeasonVoiceNarrator`, `AnalyzePlanSeasonVoiceJob`, its `PlanSeasonTool`,
`SustainedAheadOfRacePace`, `MaterialFingerprint::forSeason()`, the authorizer, age-gate, self-heal
and rule-based arms, the routing key, the `PlanRegenerated` event and its listener, the 24-hour
settings cooldown, the demo fill and every request site (manual regenerate, settings and race
changes, reconciliation, onboarding, the backfill's first week and `plan:regenerate`) are all gone.
The clamp voice kept its own row and request path then. A migration deleted the stored rows and the
`narration` flags on them; `ai_token_usages` keeps their cost history.

**`plan_day_voice`** (cut 2026-10-07, [[a-plan-day-has-no-narrated-read]]). The per-day
"Temari's read" mostly repeated the day card and the run detail, cost an LLM call per credited day
plus re-reads after edits and make-ups, kept producing edge cases, and only ever showed for
the current week. The enum case, `PlanDayVoiceNarrator`, `AnalyzePlanDayVoiceJob`, its `PlanDayTool`,
`MaterialFingerprint::forPlannedSession()`, the authorizer, age-gate, early-pass and rule-based arms,
the routing key, the `narration:eval` fixtures and every request site (reconciliation, the demo
ingest, plan edits, make-ups, the return job, the early-pass settle and `plan:regrade-season`'s
backfill) are all gone, and the Plan day panel no longer renders a read. Unlike the cuts below, a
migration deleted the stored rows and the `narration` flags on them; `ai_token_usages` keeps their
cost history.

**`PastYouTool` / `LatestPastYouTool`** (cut 2026-09-19). Two live checks
each re-encoded the past-you delta the tools handed
`PostRunSpeechNarrator` and `BriefingMascotVoiceNarrator` — a signed number plus
a composite direction, then an unsigned magnitude plus a relation word — and
each still let the narrator invert a fact about half the time: the model
builds a mood from the rest of the context, then states the comparison to fit
that story, regardless of how the numbers are shaped. The decision was that no
narrator states this comparison at all, so nothing legitimate was left for
either tool to hand over. `PastYouMatcher::findMatchContext()` survives —
`RunController` reads it directly to render the fact line on the run-detail
page (`PastYouCard.tsx`), no LLM involved. `PostRunSpeechNarrator` and
`BriefingMascotVoiceNarrator` are otherwise unaffected; their prompts now
forbid comparing to a specific past run instead of inviting it.

**`plan_week_voice`** (cut 2026-09-17). Ahead-of-time plan narration was decided against for
the week-adaptation surface specifically: the week's headline/detail/deload/quality chips already
say why the week looks the way it does, deterministically, off `PlanAdaptation` — the LLM line on
top of it was rendered at `SeasonWeekRow`'s collapsed take, never load-bearing. The enum case,
`PlanWeekVoiceNarrator`, `AnalyzePlanWeekVoiceJob`, its `PlanWeekTool`, the authorizer arm, the
`BackfillAgeGate` arm, the rule-based arm, the routing key and the two `PlanNarrationRequester`
dispatch sites (`requestWeek()`'s week block, `ensureDemoFilled()`'s week block) are all gone.
`plan_day_voice` and `plan_season_voice` are unaffected. No pruning migration: existing
`plan_week_voice` rows are left in the table exactly as `pr_context` was —
[`KnownAnalysisTypeScope`](../../app/Models/Scopes/KnownAnalysisTypeScope.php) excludes them
from every normal query the moment the enum case is gone, so nothing renders, self-heals,
dead-letters or re-requests them; `Analysis::toPayload()` is never reached for one because
`PlanNarrationRequester::payloadsForCurrentWeek()` no longer looks for a week row at all.

**`pr_context`** (cut 2026-09-04). Narrated once per beaten personal record on every ingest, resumed
by self-heal, re-staged on activity delete — and **never rendered anywhere**. No controller built a
payload for it and nothing in `resources/js/` read it outside the generated enum and the
`/devtools/narration` admin list. Real spend, no output. The enum case, narrator, job, its
`PersonalRecordTool`, the authorizer arm, the ingest dispatch, the self-heal sweep, the age-gate arm,
the rule-based arm and the routing key are all gone. PR celebration survives: `PostRunSpeechNarrator`
already carries `PersonalRecordsTool`.

No pruning migration was needed.
[`KnownAnalysisTypeScope`](../../app/Models/Scopes/KnownAnalysisTypeScope.php) filters rows whose
type is no longer a live case at the query boundary, so retiring a case cannot crash a read.

The lesson generalises: the old version of this note asserted that no type was orphaned, and it was
right about the direction it checked — every type *was* dispatched. Nothing checked whether every
type was *displayed*. The table above now carries a "renders" column for that reason.

## What it costs

Spend is metered per call into `ai_token_usages` on the separate `analytics` connection, written by
[`RecordTokenUsageAction`](../../app/Actions/AI/RecordTokenUsageAction.php) into
[`TokenUsage`](../../app/Models/AI/TokenUsage.php). A write failure is swallowed and logged, so
metering never fails a call that already succeeded.

**This note deliberately carries no cost table.** `/devtools/narration` renders spend live with kind,
origin and range filters, and a frozen table here would duplicate a working page and then rot. Run
the query instead — the `(created_at, kind)` and `(created_at, origin)` indexes make it cheap:

```sql
SELECT kind,
       origin,
       COUNT(*)               AS calls,
       SUM(total_tokens)      AS tokens,
       SUM(cached_tokens)     AS cached_tokens,
       ROUND(AVG(steps), 1)   AS avg_steps,
       ROUND(AVG(latency_ms)) AS avg_ms
FROM ai_token_usages
WHERE created_at >= NOW() - INTERVAL 30 DAY
GROUP BY kind, origin
ORDER BY tokens DESC;
```

```bash
./vendor/bin/sail artisan tinker --execute 'print_r(DB::connection("analytics")->select("<query>"));'
```

`kind` names the narrator and `origin` names what started it, so the two together answer questions
neither can alone: whether `post_run_speech` spend is ingest or people pressing "Reread", and whether
recovery is quietly re-billing. Rows written before the origin column defaulted to `unknown`; so does
any dispatch site that forgets to declare itself, which is deliberate — unattributed is visible,
a wrong default is not.

## The prod rebuild

The v2 cutover wipes production and re-syncs from Strava with nothing preserved: re-register,
re-authorise Strava, re-enter the race goal and training preferences. Three consequences for spend,
all of them one-offs worth knowing before the day:

- **Everything older than 84 days comes back rule-based, permanently.** The re-synced history runs
  through `BackfillAgeGate` exactly as a first-time backfill would, so only the last twelve weeks are
  narrated by a model. That is the gate working as designed ([[twelve-week-narration-cutoff]]), not a
  failure to fix on the day.
- **And the last twelve weeks come back rule-based too, past the last 7 days, until asked for.**
  Every re-synced run predates the new Strava connection, so the whole import is history: the last
  7 days of it narrate automatically on ingest, exactly as a first-time backfill's do, and the rest
  hydrates in full and narrates on demand, one run at a time ([[history-narrates-on-demand]]).
- **The backfill is staggered, not bursty.** `ai.backfill_stagger_seconds` spaces successive cascades
  6 minutes apart per user, so a large re-sync spreads over hours rather than firehosing the LLM. The
  reserved slot is cached as a Unix timestamp, not a Carbon instance — every serializing cache store
  (redis/database/file) unserializes through `config('cache.serializable_classes')`'s allow-list, which
  Carbon isn't in ([StaggerBackfillAction](app/Actions/AI/StaggerBackfillAction.php)).
- **The daily cost ceiling still applies.** If the narratable slice of the re-sync exceeds it, the
  remainder is filled rule-based and marked `Done` rather than left empty — and it will not
  re-narrate itself later.

## See also

- [[ai-pipeline]] — the machinery each dispatch flows through.
- [[ai-narration-internals]] — prompt construction and the rule-based filler.
- [[narrator-tiers-are-reviewed-config]] — which tier each kind runs on.
- [[bounded-self-heal-and-dead-letter]] · [[cost-ceiling-degrades-to-rule-based]] ·
  [[twelve-week-narration-cutoff]] · [[demo-user-billing-exclusion]] ·
  [[scoped-run-qa-not-an-analysis-row]] · [[narration-spends-only-on-active-athletes]] ·
  [[history-narrates-on-demand]].
