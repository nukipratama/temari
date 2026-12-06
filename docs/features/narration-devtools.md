---
title: Narration devtools
description: The ops-gated narration console — a status board of faults, today's spend against its ceiling, a daily cost chart stacked by narrator, per-athlete rows, the rule-based ledger, and the kind/deployment/origin breakdowns.
tags: [feature, ai]
status: living
reviewed: 2026-09-18
code_refs:
  - app/Livewire/Pulse/NotificationDeliveryHealth.php
  - app/Livewire/Pulse/SelfHealAttempts.php
  - resources/views/vendor/pulse/dashboard.blade.php
  - resources/js/pages/Narration/Overview.tsx
  - resources/js/pages/Narration/helpers.ts
  - resources/js/pages/Narration/types.ts
  - app/Http/Controllers/NarrationOverviewController.php
  - app/Services/AI/TokenUsageReport.php
  - app/Services/AI/TokenUsageQuery.php
  - app/Services/AI/CeilingOverride.php
  - app/Services/AI/AnalysisOrigin.php
  - resources/js/components/narration/UsageFilters.tsx
  - resources/js/components/narration/FaultStrip.tsx
  - resources/js/components/narration/TodayPanel.tsx
  - resources/js/components/narration/actions.tsx
  - app/Services/AI/CostCeilingLedger.php
  - resources/js/components/narration/CostChart.tsx
  - resources/js/components/narration/NarratorRanking.tsx
  - resources/js/components/narration/chartBands.ts
  - resources/js/components/narration/AthletesPanel.tsx
  - resources/js/components/narration/LastOpen.tsx
  - resources/js/components/narration/RuleBasedPanel.tsx
  - resources/js/components/narration/SpendBars.tsx
  - resources/js/components/narration/DeploymentTable.tsx
  - resources/js/components/narration/KindTable.tsx
  - resources/js/components/narration/DataTable.tsx
  - docker/Caddyfile
  - routes/web.php
---

# Narration devtools

`/devtools/narration` is the operator's view of what narration is costing, per athlete. It is not part of the runner-facing app — it has no `auth` middleware so ops can open it without a Strava session, and is gated by a separate devtools password instead (see Access below).

**Navigation:** `route('devtools.narration')` → `/devtools/narration`. Named route: `devtools.narration`. It was `/devtools/ai-usage` until 2026-09-10; that path is a permanent redirect, so old bookmarks and links keep working.

## System dependencies

- **Cost ceiling** — spend is bounded by [[idempotent-dispatch-cost-ceiling]] (dispatch-time) and the execution-time guard in `AnalyzeBaseJob`. Past the ceiling narration is served rule-based rather than paused, per [[cost-ceiling-degrades-to-rule-based]]. Two stops enforce that: the per-athlete slice, and the pause tokengate's spent key budget trips, which degrades everyone at once ([[gateway-budget-is-the-app-wide-cap]]).
- **Analytics DB** — metering rows live on the separate `analytics` connection; see [[analytics-db]].
- **AI pipeline** — all analyses are produced by [[ai-pipeline]].

## What it shows

[Overview.tsx](../../resources/js/pages/Narration/Overview.tsx) is pure composition; each block below is its own component under [components/narration/](../../resources/js/components/narration/AthletesPanel.tsx), and the shared formatting and payload shapes live in [helpers.ts](../../resources/js/pages/Narration/helpers.ts) / [types.ts](../../resources/js/pages/Narration/types.ts). The page has two tabs over one shared range filter.

### The overview tab

Rebuilt as a status board: faults first, then
today's number, then who and what drove it, then the rule-based ledger.

- A **fault region** ([FaultStrip](../../resources/js/components/narration/FaultStrip.tsx)): one tile per open fault — generation paused (any reason but the budget), a spent tokengate budget (with the pause's trip time), athletes capped today, dead-lettered blocks, content-filter trips — each with the action that fixes it (the existing **recover all** / per-athlete **retry failed** buttons, factored into [actions.tsx](../../resources/js/components/narration/actions.tsx)). The whole region collapses to a single "nothing on fire" line when none of those are true, so the presence or absence of the block is the signal, not a chip to scan.
- **Today** ([TodayPanel](../../resources/js/components/narration/TodayPanel.tsx), which absorbed the old CeilingHeader): today's app-wide spend at display size, its token total and cached slice beside it, and "paused: tokengate budget spent" with the trip time while the budget pause holds; three labelled references sit beside it — the median day over the last 30, yesterday, and the busiest day before today — with no meter, since the budget itself lives in tokengate ([[gateway-budget-is-the-app-wide-cap]]). The median/yesterday/busiest references also carry the token count of that same day. The capped-athlete count, the pause reason and the recover action moved to the fault region above, since those are faults rather than a reading of today.
- **Who and what drove it**, side by side: the **daily cost chart** ([CostChart](../../resources/js/components/narration/CostChart.tsx), one bar per day stacked by the narrator kind that billed it, with an athlete filter that narrows the whole series to one athlete, and the same median drawn as a dashed reference line) beside a **ranked by-narrator list** ([NarratorRanking](../../resources/js/components/narration/NarratorRanking.tsx), cost, tokens *and* calls per kind, replacing the chart's own wrapping legend; both share their band colours via [chartBands.ts](../../resources/js/components/narration/chartBands.ts)). Below that, **athlete rows** ([AthletesPanel](../../resources/js/components/narration/AthletesPanel.tsx), one flex row per athlete rather than a table): name and tags, the last app open with an "away: scheduled narration paused" badge whenever the scheduler's own `RecentlyActiveUsers::includes()` rejects the athlete ([LastOpen](../../resources/js/components/narration/LastOpen.tsx); the demo account reads "demo (never stamped)"), today against that athlete's own ceiling as a meter (honouring a today-only [CeilingOverride](../../app/Services/AI/CeilingOverride.php)), 7d, 30d, calls, a 30-day token total (the same window as calls, not the money columns' per-period split), and a 30-day [SpendBars](../../resources/js/components/narration/SpendBars.tsx) strip. A deleted account collapses into a `<details>` rollup below the live rows instead of taking a full row. Flags and the dead-letter count are not columns here any more — a dead-lettered block is a fault (above), and flags are a quality signal (the breakdown tab).
- The **rule-based ledger** ([RuleBasedPanel](../../resources/js/components/narration/RuleBasedPanel.tsx)), app-wide: one row per reason a block was served rule-based instead of by the LLM — `demo`, `capped`, `return`, `history`, `short_run`, `content_filter`, `rejected_output`, `unattributed` — with its count and which athletes contributed it, plus two anchors (how much pre-dates `served_by`, how much the LLM wrote). `content_filter`, `rejected_output` and `unattributed` render in ember: they are the reasons that should not be there.
- The money columns and the sparkline are **fixed 30-day windows**, not the selected range, so "today against their ceiling" keeps meaning the same thing whatever range is chosen. The quality columns follow the range.
- The producer split has three buckets, not two: `served_by` is null for every row narrated before the column shipped ([[narration-analytics-are-joinable]]), so **unknown** is its own number rather than being counted as rule-based.

**Why a rule-based fill happened.** `ai_analyses.rule_based_reason` ([AnalysisOrigin](../../app/Services/AI/AnalysisOrigin.php), reused rather than a parallel enum) is written at every rule-based `markDone()` site this page reads from: the content-filter fallback in `AnalyzeRowJob`/`AnalyzeGroupJob` (`ContentFilter`), the rejected-output fallback in `AnalyzeGroupJob` when a validator rejects a rewrite too (`RejectedOutput`, [[the-post-run-speech-is-checked-before-it-is-saved]]), the cost-ceiling degrade path in `AnalysisRowState::degradeToRuleBased()` (`Capped`), `NarrateOnReturnJob`'s away-catch-up fills (`Return`), every demo fill (`Demo`), runs, weeks and months past the backfill age cap or from before the Strava connect (`History`), and runs too short to narrate (`ShortRun`). `AnalysisRowState::serveRuleBased()` takes the reason as a required argument, so a new fill site cannot leave it null. [TokenUsageReport::athletes()](../../app/Services/AI/TokenUsageReport.php) groups by it to build `served.reasons`; a demo athlete's rule-based fills always count as `demo` regardless of the stored column (derived from `is_demo`, since the demo account's narration is rule-based by design rather than by exception), and a null or not-yet-taxonomised value counts as `unattributed` — the same argument the pre-existing `unknown` bucket already makes for `served_by`.

### The breakdown tab

- **by kind** ([KindTable](../../resources/js/components/narration/KindTable.tsx), which narrator), **by deployment** ([DeploymentTable](../../resources/js/components/narration/DeploymentTable.tsx), which gateway tier served the call) and **by origin** ([OriginTable](../../resources/js/components/narration/OriginTable.tsx), what started it). All share the operator-only [DataTable](../../resources/js/components/narration/DataTable.tsx) shell, which takes its empty state from the caller and heads itself with the operator [SectionHeading](../../resources/js/components/narration/SectionHeading.tsx), not the product's mono `Eyebrow`.
- Each **by kind** row carries an agent summary line under its name — `3.5 steps · 638 cached (71%) · 18% reasoning`. Every narrator is a tool-calling agent, so one row can span several model turns: without the step count an expensive block is indistinguishable from a chatty one. The cached figure is the raw token count, not just the percentage, so it reads as a fact rather than a derived composite. The line is **absent, not zeroed**, for kinds whose rows predate those columns, since zero would read as "never cached, never reasoned" rather than "never measured".

The kind, origin and from/to date controls ([UsageFilters](../../resources/js/components/narration/UsageFilters.tsx)) re-query the same endpoint via `router`, and stay visible on both tabs.

**The attention panels are not here.** Dead-lettered, failed-under-budget and stuck blocks are a per-athlete question, so they live on the athlete page rather than on the overview; what the overview keeps is the dead-letter *count* per athlete and the two actions that recover them.

## Server side

[NarrationOverviewController::show](../../app/Http/Controllers/NarrationOverviewController.php) validates the optional `range` / `from` / `to` / `kind` / `origin` / `athlete` filters and resolves the relative range token to concrete dates on every request, so a preset link never goes stale. It delegates to [TokenUsageReport](../../app/Services/AI/TokenUsageReport.php): `build()` for the totals and the breakdowns, `dailyCostByKind()` for the stacked series, and `athletes()` for the athlete rows. The report only costs, rolls up and labels; every read behind it lives in [TokenUsageQuery](../../app/Services/AI/TokenUsageQuery.php). Every cost figure sums the `cost_usd` each call stored from the gateway's reported cost ([[llm-cost-comes-from-the-gateway]]); the (kind, model) read still groups by `model` so the per-deployment table can show it.

The metering rows (`ai_token_usages`) live on the separate `analytics` connection, not the app database — see [[analytics-db]]. Spend, narration rows and athlete identity therefore sit on different connections and are stitched in PHP rather than joined in SQL. Each usage row also carries the `analysis_id` it paid for and the run's `tool_calls` trace, and the operator actions on this page are audited to `devtools_actions` on the same connection — see [[narration-analytics-are-joinable]].

## Surface split with /devtools/pulse

This page owns **money**: spend per athlete, the ceilings, the per-model breakdowns, and the dead-letter re-arm. `/devtools/pulse` owns **health**: pipeline state, Strava, scheduler runs, the kill switches, notification delivery outcomes ([NotificationDeliveryHealth](../../app/Livewire/Pulse/NotificationDeliveryHealth.php)) and the per-block retry budget ([SelfHealAttempts](../../app/Livewire/Pulse/SelfHealAttempts.php)). The split is why a new operational signal goes to Pulse rather than growing this page, and why this page stays a first-party Inertia screen rather than becoming Livewire. App-wide spend and the gateway's key budget are charted by homeward's Grafana tokengate dashboard, so Pulse's AI pipeline card shows only what temari alone knows: the heaviest athlete against the per-athlete ceiling and how many athletes hit it today.

Pulse renders outside the Inertia shell, so its layout loads only the packaged `pulse.css`; [resources/views/vendor/pulse/dashboard.blade.php](../../resources/views/vendor/pulse/dashboard.blade.php) registers `app.css` through `Pulse::css()` so the first-party cards can use the semantic `--color-*` tokens. Pulse's own stylesheet is unlayered and therefore still outranks the Tailwind v4 layers on every class the two vocabularies share, which is what keeps the stock cards looking stock. Utilities that Tailwind v3 initialises on `*` (`border-color`, the `--tw-ring-*` group) cannot be overridden that way, so the first-party cards use tinted backgrounds rather than rings or borders. The same file resolves `localStorage.theme` from the app's own stored ground (falling back to `prefers-color-scheme` when nothing is stored), so Pulse's switcher tracks the app instead of the operator's OS independently.

## Access (ops-gated)

The route in [web.php](../../routes/web.php) (`devtools.narration`) is gated **in every environment except `local`** by HTTP Basic Auth against one shared devtools password ([EnsureDevtoolsAccess](../../app/Http/Middleware/EnsureDevtoolsAccess.php), `config('devtools.password')`), fully independent of the Strava/`is_admin` session. Only `APP_ENV=local` skips the gate; an empty `DEVTOOLS_PASSWORD` challenges every request in every other environment, so a missing password fails closed. Tests that reach these routes set the password and send the Basic credential. Five wrong passwords from one IP within a minute lock that IP out with a 429 for the rest of the minute, even for the correct password; requests that carry no password do not count toward it. The same middleware covers Horizon and Pulse (via their own `middleware` config), so all three dashboards sit behind one shared credential the browser caches per-origin — switching which Strava account is logged in doesn't affect it. A small landing page at `/devtools` links to all three. Every entry point (the `/devtools` route group, Horizon's and Pulse's own routes, and the Livewire update route Pulse's live cards POST through) is throttled at `60,1,devtools` (60 requests/minute/IP, one bucket for all four) to blunt password brute-forcing, generous enough to not trip Pulse's 5s card polling. The `viewHorizon`/`viewPulse` gates (checked internally by those packages) now always return true; they're a rubber stamp, since real enforcement happens in the middleware upstream. In production Cloudflare Access fronts the edge as well.

## See also

This dashboard *reports* on the spend; the controls that *bound* it — the idempotency guard and the daily cost ceiling that stops over-billing — are in [[idempotent-dispatch-cost-ceiling]]. For how analyses get produced in the first place, see [[ai-pipeline]]. Storage: [[analytics-db]].
