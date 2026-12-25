---
title: Dashboard
description: The home page — a color hero with today's session and Temari's line, the week in bars, then one line of you against past you
tags: [feature, dashboard]
status: living
reviewed: 2026-12-23
code_refs:
  - resources/js/pages/Home.tsx
  - app/Http/Controllers/DashboardController.php
  - resources/js/components/home/WeekPlanWidget.tsx
  - app/Services/Run/Plan/CurrentWeekPlanBuilder.php
  - app/Services/Run/Plan/WeekSizeExplainer.php
  - resources/js/components/plan/WeekSizeLine.tsx
  - resources/js/components/home/PastYouCard.tsx
  - resources/js/components/home/EvidenceList.tsx
  - resources/js/components/home/TodaySession.tsx
  - resources/js/components/home/TodayNotes.tsx
  - resources/js/components/temari/EffortHero.tsx
  - resources/js/components/home/RaceOutcomePrompt.tsx
  - resources/js/components/home/TimeTrialPrompt.tsx
  - resources/js/components/plan/DeltaPair.tsx
  - resources/js/lib/verdict.ts
  - resources/js/lib/todayHero.ts
  - resources/js/lib/plan.ts
---

# Dashboard

The app's home (`/`). In the order the page draws them: the color hero with today's session and Temari's line, what changes how today should be run, any race or trial waiting on an answer, the week in bars, then one line of you against past you. Everything longer opens on a tap: the pace range, the session's shape and the full read behind `read more`, the verdict and its matched runs behind the score. The deep stats — vitals and condition — live on `/trends`, see "Where the deep stats went" below. Server entry is [DashboardController](app/Http/Controllers/DashboardController.php) (`__invoke`), rendering the [Home](resources/js/pages/Home.tsx) page. Home has no visible title, so it opens with a visually hidden `h1` ("today", matching the nav label).

**Navigation:** `route('dashboard')` → `/`. Named route: `dashboard`. `/` is dispatched by [RootController](app/Http/Controllers/RootController.php), which branches on auth: a guest gets the landing page ([[landing]]) and a signed-in user is delegated here. `route('dashboard')` therefore resolves for guests too — it answers with the landing page rather than a redirect.

## System dependencies

- **Past You** — `pastYouTrend` comes from `PastYouTrendBuilder::payload`, which memoizes `build` per runner per day. See [[past-you-engine]].
- **AI narration** — today's voice block is an `Analysis` row from the [[ai-pipeline]].
- **Training metrics** — `load` comes from `TrainingLoad::summary`. See [[training-load-metrics]].
- **Plan** — `weekPlan` comes from `CurrentWeekPlanBuilder::forUser`, the same phase/volume computation [[plan-periodizer]] uses for the full multi-week arc. See below.

## This week's plan

[WeekPlanWidget](resources/js/components/home/WeekPlanWidget.tsx) renders whenever `weekPlan` is non-null: "18.2 km this week" (the week's `WeeklySnapshot.distance_km`) "of 26.9" (`planned_km_this_week`, the week as it ends if the athlete follows the plan from today, [[the-week-total-is-the-week-the-plan-asks-for]]) and the phase in Plan's words (`seasonPhaseKey()`, so a week before the race block reads "maintain"), a delta pair against the un-eased total when a recorded ease took km off the week, then the seven days as effort-colored distance bars, today's ringed, each opening its day in Plan. All of it comes straight from `CurrentWeekPlanBuilder::forUser`'s payload — the same [PlanRenderer::dayPayload](app/Services/Run/Plan/PlanRenderer.php) shape Plan's own week rows render, so nothing shown here can numerically drift from the Plan page. A past day that was run is one solid bar as tall as the actual distance; one that was not, missed or skipped, is a hollow dashed bar at its planned height with no number ([[week-bars-carry-no-status-mark]]). Today is solid as far as it was run and faint for what is left; a day still ahead is a faint bar with the planned distance. The status is in each day's accessible name. A rest day someone ran anyway shows its `actual_km` on its own over a neutral bar, since the plan gave it no effort. The week's session count and TRIMP are not on Home; Trends carries load.

`snapshot` is **the current week's row or null**, never the newest one behind it: the card reads it as this week's actual against `planned_km_this_week`, and an athlete whose open week has no snapshot yet (a fresh signup mid-backfill) would otherwise be shown a previous week's distance as their own week's total.

In a week when something changed (a recovery week, the first taper week, a new comeback step, or the level moving), the widget also says why the week is this size under its km figure, with the numbers one tap away ([WeekSizeLine](resources/js/components/plan/WeekSizeLine.tsx), the `weekSize` prop from `WeekSizeExplainer::changeFor()`). Any other week ships it null. See [[the-plan-explains-its-size-in-fixed-wording]].

Without a plan the widget is not drawn; the hero states the week instead, see below.

## The verdict

[PastYouCard](resources/js/components/home/PastYouCard.tsx) closes the page with the verdict as a count of matched runs ("3 better, 1 worse"). A tap opens the call in Temari's voice, the averages that back it, the window it covers and the matched runs. Its copy is rule-based, not a narrated block — [verdict.ts](resources/js/lib/verdict.ts) turns the `pastYouTrend` payload into the score, the headline and the supporting line, so the claim costs no tokens and can never contradict the numbers beside it.

All four outcomes render here (`improving` / `plateaued` / `slipped` / `mixed`), stated plainly, once, in the same type: a page that only looks good when the news is good would not be keeping score. See [[voice-and-tone]] and [temari-keeps-score-persona](docs/decisions/temari-keeps-score-persona.md).

The headline says which reading carried the call, from the payload's `verdict_metric`, `pace_relation` and `hr_relation` ([improvingHeadline](resources/js/lib/verdict.ts)). An `improving` window whose every pair was decided on efficiency reads "faster at the same heart rate" when the mean pace gain clears 2% and the mean HR moved no more than 2 bpm either way (`hr_relation` is `same`), or "same pace, lower heart rate" inside the pace band. A faster window whose HR moved further, or whose pace slipped by more than 2%, gets the neutral "running better" wording. A pace-decided window says "faster". A window that mixed efficiency and pace pairs gets neutral wording, so no line claims heart rate for a pair decided on pace. A `plateaued` window where most flat pairs got faster at a higher HR reads "faster, but it cost more heart rate." ([flatPairsCostHeartRate](resources/js/lib/verdict.ts)). No efficiency number or percentage is rendered anywhere; the supporting line states the mean pace and HR deltas as raw facts.

## The evidence

[EvidenceList](resources/js/components/home/EvidenceList.tsx) renders the 2 to 4 matched pairs the verdict was computed from, one row each: what made the pair comparable (distance, and the run it was matched against) with the recent run's effort word beside it (`5.4 km vs jun 4 · steady`), the readings before and after, and the delta, toned by the pair's `direction`. Each row links to the run it was measured on, and rows are split by a neutral dashed divider while the effort colour stays on the left bar.

Every row shows **average pace and average HR for both runs** (HR is left off when either run has none), because an efficiency call is made from both. The delta pill follows the pair's own `metric` from the server ([deltaLabel](resources/js/lib/verdict.ts)): a pace-decided row shows a signed `s/km`, an efficiency-decided row says "less work" or "more work" in words, and a flat row says "holding".

## No verdict yet

On `not_enough_history` the same card says so in place of a score, with what is still missing beneath, so the USP never claims a reading it does not have. The pairs it did find are still a tap away.

`comparison_count` distinguishes no history, a single near miss, and an early read with two pairs:

- **0 pairs** — nothing comparable in the window at all.
- **1 pair** — a near miss. The single pair is still rendered as evidence, so the runner can see they are one comparable run away from a verdict rather than being told a flat "nothing yet".
- **2 pairs** — both rows render as an early read, with no verdict: one more comparable run is needed before the card calls a trend.

## Today's session

[TodaySession](resources/js/components/home/TodaySession.tsx) opens the page with [EffortHero](resources/js/components/temari/EffortHero.tsx), which [todayHero()](resources/js/lib/todayHero.ts) fills from `weekPlan`'s row for today and the week's snapshot:

- **A session**: its effort color, the km to run with the session and its target in brief (`targetLabel()` in [lib/plan.ts](resources/js/lib/plan.ts)); once run, the km run against the distance the day was judged at (`prescribed_km`, or `distance_km` before it is judged), the same distance the briefing quotes.
- **Rest**: the dark block with the word "rest" and the week so far.
- **Race day** (`weekPlan.race_today`): the lime block with the goal time and its pace, or the distance when no goal is set.
- **Yesterday's missed session** (`weekPlan.missed_yesterday`): a row inside today's hero that opens its day in Plan. [SessionEditRules::movableYesterday()](app/Services/Run/Plan/SessionEditRules.php) ships the date only while the session still has a day in the week to move to, so the row never leads nowhere.
- **No plan**: this week's km and a link to set one up.

[TodayNotes](resources/js/components/home/TodayNotes.tsx) keeps in the open what changes how today should be run, and draws nothing on a day with nothing to say. One of its lines is the weather: on the few days when rain or unusual heat should change the run, the `weatherLine` prop carries one fixed line, null on every other day (see "The line before a run" in [[weather-integration]]).

On a planned rest day, `read more` also carries one deterministic, rule-based fact: [RestDayEasePace](app/Services/Run/Metrics/RestDayEasePace.php) compares, over the trailing 12 weeks, the mean easy-band pace (`PastYouMatcher::paceBand`, on elapsed time, matching `ActivityDetail::paceSecPerKm()`'s convention) of easy runs the calendar day right after a no-run day against every other easy run, and reports the gap once each side has at least 5 samples and the gap itself is at least `RestDayEasePace::MIN_DELTA_SEC_PER_KM`, null otherwise. `DashboardController` reads today's own `PlannedSession` once to decide whether to ship it at all, and only then as an `Inertia::defer` prop (`restDayEasePace`), so a training day pays for neither the query nor the round-trip. The number is display-only: it never reaches a narrator.

Behind `read more`, [sessionDetails()](resources/js/lib/todayHero.ts) gives what the hero left out: the pace range, the session's shape, what it is for (except on an easy day, whose line never changes) and why it was set. A day the plan has already judged states both sides instead, one line each — `asked N km · …` then `ran N km · …` — from the same `judgedDayResult()` the Plan page's day rows read. The advised session leads: a recorded readiness ease, or today's advisory before the 00:01 recorder has run, is the session itself, so the hero shows the eased session and the notes show what it replaced as a delta pair (tagged `eased`, see [DeltaPair.tsx](resources/js/components/plan/DeltaPair.tsx)) with the reason beneath. A pinned or Race day keeps its prescription and carries the advice as one `advice_note` line. The notes also carry one hard-minute line when the week's budget is nearly gone: `weekPlan` ships the week's `hard_budget` and `hard_bookings` (hard minutes still booked by date, from [WeekHardBudget](app/Services/Run/Plan/WeekHardBudget.php), the figures the Plan page's wallet reads), and `hardBudgetNote()` in [lib/plan.ts](resources/js/lib/plan.ts) writes "16 hard min left this week. sunday's finish needs 15, so today stays easy." when the minutes left are fewer than the days ahead need plus 10. It stays quiet on a day that is itself the booked hard session, or is done or skipped. A credited run shows a `result_note` in the grading's own words when the effort and the distance tell different stories (hard effort on an easy day, an eased tempo run anyway, an unreadable effort that counts distance only). See [[the-advised-session-leads-every-day]], [[the-eased-session-leads]] and [[the-clamp-explains-itself]].

A skipped today turns the hero into a rest block with one rule-based line saying the day won't be scored or count against the week, and a **restore** button that sends the Plan page's own `PATCH /plan/sessions/{id}` with `skipped: false, pinned: false` and toasts `restored` once it lands ([TodaySession](resources/js/components/home/TodaySession.tsx)). Neither the skip nor the restore re-narrates a briefing already written ([[llm-triggers]]).

When a race date has passed with its outcome still pending, Home asks about it once: [RaceOutcomePrompt](resources/js/components/home/RaceOutcomePrompt.tsx) ("how did your race go?") links to `/race`, fed by the lazy `pendingRaceOutcome` prop in [DashboardController](app/Http/Controllers/DashboardController.php). Nothing counts as a miss until the athlete answers ([[a-race-outcome-is-confirmed-not-assumed]]).

A time trial whose run did not clear the bar on its own gets the same once-only ask: [TimeTrialPrompt](resources/js/components/home/TimeTrialPrompt.tsx) ("was saturday's 5K your all-out trial?") posts the answer to the plan's time-trial route, fed by the lazy `pendingTimeTrial` prop in [DashboardController](app/Http/Controllers/DashboardController.php). Only an all-out answer makes it fitness evidence ([[a-time-trial-every-six-weeks]]).

The hero's voice line is the briefing's `title`, from `briefing.mascotVoice`; `read more` ([FoldToggle](resources/js/components/temari/FoldToggle.tsx), folded on every mount) opens the `body` through [AnalysisStatus](resources/js/components/temari/AnalysisStatus.tsx). While the read is queued, being written or has failed the line says so in the same place; until an account's first briefing is written the composer sends [`firstRead`](app/Services/Run/Story/BriefingResult.php) and, unless that read failed, the line reads "temari is reading your first week…". Without a plan the line is the fixed invitation to set one up and the whole briefing sits behind `read more`. The flag costs no extra query — it comes back with today's row in the one read the composer already does. The briefing is a headline and a story: [BriefingMascotVoiceNarrator](app/Services/AI/Narrators/BriefingMascotVoiceNarrator.php) names its one `reading` first (`plan_reason`, `week_so_far`, `last_run`, `load`, `readiness`, `streak` or `pattern`; the post-run variant picks from `just_ran` plus a subset), then writes a `title` that names today's session with a hook specific to that day, never the bare "easy run, 30 minutes.", and a `body` of 120-180 words in one or two connected paragraphs, with what to watch folded into the story and at most five numbers across both. It is stored as `{title, body}` JSON through `NarrationContent`. A row without a title (everything stored before the redesign, and the rule-based and ceiling-clamp fallbacks) speaks its opening sentence as the line and keeps the rest behind `read more`. The body renders through [renderNarration](resources/js/components/temari/Citation.tsx) rather than plain bold, so the briefing may point one span of its own prose at the session it is talking about: the hero's wrapper carries `id="anchor-session-today"`, and clicking the cited words scrolls to it and rings it. The server drops a citation the plan does not back, and the client drops one this page draws no element for, so the affordance only ever appears when there is something to show. See [[citations-go-where-the-prose-already-points]].

The whole briefing object is assembled server-side by [BriefingComposer::compose](app/Services/Run/Story/BriefingComposer.php) — a single Analysis row, the daily voice (the featured-kartu voice that used to sit beside it was swept). It is its own [[ai-pipeline]] block with independent retry. The signals their prompts read come from the context builders in [[ai-narration-internals]]; the vibe that colours Temari's tone is [[vibe-and-mood]].

## Where the deep stats went

Home used to close on a `WeekStatsDisclosure` — a closed `Collapsible` holding a runs/km/TRIMP strip, the vital bars, and a last-run / condition pair. It is **deleted**. The week's distance sits above the week bars, and the deep read moved to `/trends`, which is where someone goes to ask how training is going — see [[trends]].

`VitalBars`/`TrainingLoadCard` (the vibe/readiness/recovery bars and the fitness/fatigue/strain mini card that briefly lived on `/trends` under a range toggle) are **deleted**: the toggle-driven `load` section was replaced with three fixed comparisons, and nothing else read those two components. `formatSignedForm` moved out of the old `pages/Home/helpers.ts` to [resources/js/lib/formStatus.ts](resources/js/lib/formStatus.ts), Trends' own last reader.

`LastRunCard` went with the disclosure rather than moving: [[run-history]] and [[run-detail]] already answer "how was the last one", and Home's `load` prop lost its last reader with it.

The featured-kartu panel was cut — the prototype's Today screen draws no Kartu surface — and
with it `briefing.featuredCardId` / `briefing.featuredKartuVoice`. The
`briefing_featured_kartu_voice` narrator, its job, its agent tool and its enum case were then swept; they had kept
generating and billing for the deleted panel.

## Empty state

When `hasRuns` is false, the page renders [EmptyRunsState](resources/js/components/run/EmptyRunsState.tsx) alone: the dark hero with one line and the one button that brings a run in (connect, reconnect or sync), see [[strava-connect]]. A brand new account is not shown a score it cannot fill.

## Notes / gotchas

- `pastYouTrend` is a **plain (eager) closure**, not `Inertia::defer()`, so the verdict is present at first paint rather than popping in after it. That is deliberate, but it means the dashboard's response time includes the verdict. That used to be ~70 % of Home's server time, so the whole payload is now cached per runner per day and invalidated at ingest (see [[past-you-engine]]); only the first load of the day pays for it. The rebuild behind that cache still calls `TrainingLoad::ctlTrend`, which is **uncached** (`summary()` is cached, `ctlTrend()` is not). If the dashboard gets slower, look there first.
- The previous dashboard (`Today.tsx`), its hero banner and the standalone `PastYouTrendCard` were **deleted** in an earlier change; the shared helper module (`pages/Today/helpers.ts`, later `pages/Home/helpers.ts`) is **deleted**: most of it was emptied out — the week-range label, the weather/location formatters and the training-load hint/tone helpers all lost their last caller with the mini cards — and `districtFromLocation` was the last export left, with no caller. Git history has them.
- The weekly recap narrative lives on [[run-history]]/Feed and [[recaps]], not the dashboard.
- `hasRuns` is a boolean backed by an [`exists()`](app/Http/Controllers/DashboardController.php) query — the page reads it for one thing, whether the empty state is drawn. It replaced `recentRuns`, an eight-row, eight-column select the deleted last-run card needed and nothing read afterwards. `EmptyRunsState`'s post-connect poll names it in place of the old prop ([EmptyRunsState.tsx](resources/js/components/run/EmptyRunsState.tsx)).
- Every Temari voice block routes through the [[ai-pipeline]]; see [[data-model]] for `Analysis`, `WeeklySnapshot`, and `StoryLine`.
