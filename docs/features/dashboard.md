---
title: Dashboard
description: The home page — today's session and the voice on it, this week's plan widget carrying the week's own numbers, then the Past You verdict and its evidence
tags: [feature, dashboard]
status: living
reviewed: 2026-12-22
code_refs:
  - resources/js/pages/Home.tsx
  - app/Http/Controllers/DashboardController.php
  - resources/js/components/home/WeekPlanWidget.tsx
  - app/Services/Run/Plan/CurrentWeekPlanBuilder.php
  - app/Services/Run/Plan/WeekSizeExplainer.php
  - resources/js/components/plan/WeekSizeLine.tsx
  - resources/js/components/home/VerdictHero.tsx
  - resources/js/components/home/EvidenceList.tsx
  - resources/js/components/home/NoVerdictPanel.tsx
  - resources/js/components/home/TodaySession.tsx
  - resources/js/components/home/RaceOutcomePrompt.tsx
  - resources/js/components/home/TimeTrialPrompt.tsx
  - resources/js/components/plan/DeltaPair.tsx
  - resources/js/components/home/NoPlanCard.tsx
  - resources/js/lib/verdict.ts
  - resources/js/lib/plan.ts
---

# Dashboard

The app's home (`/`), ported to the frozen prototype's `TodayScreen`. Three sections, in the order the page draws them: today's session and Temari's read on it, the week's plan card carrying the week's own numbers (or its empty state), then the **"am I getting better?"** verdict with the evidence behind it. The deep stats — vitals and condition — moved to `/trends`, see "Where the deep stats went" below. Server entry is [DashboardController](app/Http/Controllers/DashboardController.php) (`__invoke`), rendering the [Home](resources/js/pages/Home.tsx) page. Home has no visible title, so it opens with a visually hidden `h1` ("today", matching the nav label), and the section eyebrows below it ("Today", "This week's plan") render as `h2`.

**Navigation:** `route('dashboard')` → `/`. Named route: `dashboard`. `/` is dispatched by [RootController](app/Http/Controllers/RootController.php), which branches on auth: a guest gets the landing page ([[landing]]) and a signed-in user is delegated here. `route('dashboard')` therefore resolves for guests too — it answers with the landing page rather than a redirect.

## System dependencies

- **Past You** — `pastYouTrend` comes from `PastYouTrendBuilder::payload`, which memoizes `build` per runner per day. See [[past-you-engine]].
- **AI narration** — today's voice block is an `Analysis` row from the [[ai-pipeline]].
- **Training metrics** — `load` comes from `TrainingLoad::summary`. See [[training-load-metrics]].
- **Plan** — `weekPlan` comes from `CurrentWeekPlanBuilder::forUser`, the same phase/volume computation [[plan-periodizer]] uses for the full multi-week arc. See below.

## This week's plan

[WeekPlanWidget](resources/js/components/home/WeekPlanWidget.tsx) renders whenever `weekPlan` is non-null. It shows a credited/total progress ring reading out its own figure under a `sessions` caption, beside the two figures that say how the week actually went — `18.2 of 26.9` km (the week's `WeeklySnapshot.distance_km` against `planned_km_this_week`, the week as it ends if the athlete follows the plan from today ([[the-week-total-is-the-week-the-plan-asks-for]]), with a delta pair against the un-eased total, tagged `eased`, beneath it when a recorded ease took km off the week) and its TRIMP — then a phase badge, a 7-day day-status grid (today's cell ringed), and a link into Plan — all lifted straight from `CurrentWeekPlanBuilder::forUser`'s payload — the same [PlanRenderer::dayPayload](app/Services/Run/Plan/PlanRenderer.php) shape Plan's own week rows render, so nothing shown here can numerically drift from the Plan page. A day that has elapsed with a run logged reads as the actual distance in its status tone, with the planned figure as a muted `of 8k` line beneath it; a day still ahead reads as the plan alone. A rest day someone ran anyway shows its `actual_km` on its own — there is no planned figure for it to be "of" — the way the prototype's own wednesday cell does.

**Weather before the run.** On the few days when rain or unusual heat should change the run, today's session carries one fixed line (the `weatherLine` prop, null on every other day), read from a forecast cached ahead of time. See "The line before a run" in [[weather-integration]].

**Today's own session is not repeated here.** It used to be a footer row on this card while the voice describing it sat on the card below, so answering "what do I run, at what pace, and why is it eased" meant reading two cards. The prescription now leads [TodaySession](resources/js/components/home/TodaySession.tsx) instead, and this widget is the week at a glance.

Both halves of the ring count **training days only, against the non-rest rows this week actually holds** (`sessions_this_week`), not the baseline's weekly target — a rest day always scores `Done`, so counting it would credit a day off, and a plan created mid-week holds fewer rows than the target it was sized from. Today is credited as soon as a qualifying run syncs rather than at the next morning's compliance pass. Both rules are [today-credits-when-earned](docs/decisions/today-credits-when-earned.md). A rest day with a logged run adds nothing to either half; `extra_this_week` counts those days, and the figure carries a neutral `+N extra` beside it when any exist, so a week run past the plan never reads the same as one run to it. Two runs on one day count once, as the day does.

`snapshot` is **the current week's row or null**, never the newest one behind it: the card reads it as this week's actual against `planned_km_this_week`, and an athlete whose open week has no snapshot yet (a fresh signup mid-backfill) would otherwise be shown a previous week's distance as their own week's total.

In a week when something changed (a recovery week, the first taper week, a new comeback step, or the level moving), the card also says why the week is this size under its km figure, with the numbers one tap away ([WeekSizeLine](resources/js/components/plan/WeekSizeLine.tsx), the `weekSize` prop from `WeekSizeExplainer::changeFor()`). Any other week ships it null. See [[the-plan-explains-its-size-in-fixed-wording]].

When `weekPlan` is null the slot draws [NoPlanCard](resources/js/components/home/NoPlanCard.tsx), the prototype's `planState: 'empty'` branch: Temari's 40px gutter tag, "No plan yet." and a link into Plan. The shipped page used to render nothing here at all. It carries the week's km and TRIMP on a strip under the rule, since the plan card that normally states them is not drawn: an athlete without a plan still ran this week, and the numbers used to live in the disclosure that is now gone.

The widget's `N Credited In A Row` line and the `streak_days` metric behind it were cut: the prototype's plan card draws a credited/total ring and a phase badge, and no "in a row" line. "Streak" now survives in exactly one place, the week-grained [WeeklySnapshot::consecutiveWeekStreak()](app/Models/WeeklySnapshot.php) chip on Trends.

## The verdict

[VerdictHero](resources/js/components/home/VerdictHero.tsx) sits below the week plan card: a sans eyebrow naming the window, the call itself in Temari's narrated register (a lowercase headline) as an upright sans accent headline, and the aggregate that backs it. It carries **no mascot and no byline** — the prototype's "you vs past you" block draws neither, and the ones the shipped page had were removed. Its copy is rule-based, not a narrated block — [verdict.ts](resources/js/lib/verdict.ts) turns the `pastYouTrend` payload into a headline and a supporting line, so the claim costs no tokens and can never contradict the numbers beside it.

All four outcomes render here (`improving` / `plateaued` / `slipped` / `mixed`), each with its own tone: `improving` on the prototype's `icon-accent`, the others on tones that do not read as a celebration. `plateaued`, `slipped` and `mixed` are stated plainly, once, with the evidence split: a page that only looks good when the news is good would not be keeping score. See [[voice-and-tone]] and [temari-keeps-score-persona](docs/decisions/temari-keeps-score-persona.md).

The headline says which reading carried the call, from the payload's `verdict_metric`, `pace_relation` and `hr_relation` ([improvingHeadline](resources/js/lib/verdict.ts)). An `improving` window whose every pair was decided on efficiency reads "faster at the same heart rate" when the mean pace gain clears 2% and the mean HR moved no more than 2 bpm either way (`hr_relation` is `same`), or "same pace, lower heart rate" inside the pace band. A faster window whose HR moved further, or whose pace slipped by more than 2%, gets the neutral "running better" wording. A pace-decided window says "faster". A window that mixed efficiency and pace pairs gets neutral wording, so no line claims heart rate for a pair decided on pace. A `plateaued` window where most flat pairs got faster at a higher HR reads "faster, but it cost more heart rate." ([flatPairsCostHeartRate](resources/js/lib/verdict.ts)). No efficiency number or percentage is rendered anywhere; the supporting line states the mean pace and HR deltas as raw facts.

## The evidence

[EvidenceList](resources/js/components/home/EvidenceList.tsx) renders the 2 to 4 matched pairs the verdict was computed from, one row each: what made the pair comparable (distance, and the run it was matched against) with the recent run's effort word beside it (`5.4 km vs jun 4 · steady`), the readings before and after, and the delta, toned by the pair's `direction`. Each row links to the run it was measured on, and rows are split by a neutral dashed divider while the effort colour stays on the left bar.

Every row shows **average pace and average HR for both runs** (HR is left off when either run has none), because an efficiency call is made from both. The delta pill follows the pair's own `metric` from the server ([deltaLabel](resources/js/lib/verdict.ts)): a pace-decided row shows a signed `s/km`, an efficiency-decided row says "less work" or "more work" in words, and a flat row says "holding".

## No verdict yet

`not_enough_history` renders [NoVerdictPanel](resources/js/components/home/NoVerdictPanel.tsx) instead of a headline, so the USP never claims a reading it does not have. It is the `no-past-match` empty state from the brand set, not an error.

`comparison_count` distinguishes no history, a single near miss, and an early read with two pairs:

- **0 pairs** — nothing comparable in the window at all.
- **1 pair** — a near miss. The single pair is still rendered as evidence, so the runner can see they are one comparable run away from a verdict rather than being told a flat "nothing yet".
- **2 pairs** — both rows render as an early read, with no verdict: one more comparable run is needed before the card calls a trend.

## Today's session

[TodaySession](resources/js/components/home/TodaySession.tsx) is the one forward-looking block on an otherwise backward-looking page: Temari as a watermark beside the "Today" eyebrow, posed to the daily vibe (`briefing.mood`), forced to `sleepy` instead on a planned rest day, and thinking while today's read is written; what today asks for at full width, then the voice describing it, on a `today-accent` edged card (it moved off the `sky` panel it used to sit on, see [[design-tokens]]).

On a planned rest day, the session block also carries one deterministic, rule-based fact: [RestDayEasePace](app/Services/Run/Metrics/RestDayEasePace.php) compares, over the trailing 12 weeks, the mean easy-band pace (`PastYouMatcher::paceBand`, on elapsed time, matching `ActivityDetail::paceSecPerKm()`'s convention) of easy runs the calendar day right after a no-run day against every other easy run, and reports the gap once each side has at least 5 samples and the gap itself is at least `RestDayEasePace::MIN_DELTA_SEC_PER_KM`, null otherwise. `DashboardController` reads today's own `PlannedSession` once to decide whether to ship it at all, and only then as an `Inertia::defer` prop (`restDayEasePace`), so a training day pays for neither the query nor the round-trip. The number is display-only: it never reaches a narrator.

The prescription is `weekPlan`'s row for today, passed down by the page and drawn as one line: the session type, its distance and what it is run to, from `targetLabel()` in [lib/plan.ts](resources/js/lib/plan.ts). A day the plan has already judged states both sides instead, one line each — `asked N km · …` then `ran N km · …`, no arrows — from the same `judgedDayResult()` and shared `AskedRanResult` (see [DeltaPair.tsx](resources/js/components/plan/DeltaPair.tsx)) the Plan page's day rows read, so the two pages cannot phrase the day differently. The advised session leads: a recorded readiness ease, or today's advisory before the 00:01 recorder has run, is the session itself, so the line states the eased session as a delta pair (the replaced type and/or distance struck through, tagged `eased`) with what it was eased from and the reason beneath, as ordinary prose rather than a footnote. A pinned or Race day keeps its prescription and carries the advice as one `advice_note` line. The same slot carries one hard-minute line when the week's budget is nearly gone: `weekPlan` ships the week's `hard_budget` and `hard_bookings` (hard minutes still booked by date, from [WeekHardBudget](app/Services/Run/Plan/WeekHardBudget.php), the figures the Plan page's wallet reads), and `hardBudgetNote()` in [lib/plan.ts](resources/js/lib/plan.ts) writes "16 hard min left this week. sunday's finish needs 15, so today stays easy." when the minutes left are fewer than the days ahead need plus 10. It stays quiet on a day that is itself the booked hard session, or is done or skipped. A credited run shows a `result_note` in the grading's own words when the effort and the distance tell different stories (hard effort on an easy day, an eased tempo run anyway, an unreadable effort that counts distance only). See [[the-advised-session-leads-every-day]], [[the-eased-session-leads]] and [[the-clamp-explains-itself]]. When no plan covers today the block is the voice alone.

A skipped today swaps the prescription and the voice for "skipped today", one rule-based line saying the day won't be scored or count against the week, and a **restore** button that sends the Plan page's own `PATCH /plan/sessions/{id}` with `skipped: false, pinned: false` and toasts `restored` once it lands ([TodaySession](resources/js/components/home/TodaySession.tsx)). Neither the skip nor the restore re-narrates a briefing already written ([[llm-triggers]]).

When a race date has passed with its outcome still pending, Home asks about it once: [RaceOutcomePrompt](resources/js/components/home/RaceOutcomePrompt.tsx) ("how did your race go?") links to `/race`, fed by the lazy `pendingRaceOutcome` prop in [DashboardController](app/Http/Controllers/DashboardController.php). Nothing counts as a miss until the athlete answers ([[a-race-outcome-is-confirmed-not-assumed]]).

A time trial whose run did not clear the bar on its own gets the same once-only ask: [TimeTrialPrompt](resources/js/components/home/TimeTrialPrompt.tsx) ("was Saturday's 5K your all-out trial?") posts the answer to the plan's time-trial route, fed by the lazy `pendingTimeTrial` prop in [DashboardController](app/Http/Controllers/DashboardController.php). Only an all-out answer makes it fitness evidence ([[a-time-trial-every-six-weeks]]).

It renders `briefing.mascotVoice` through [AnalysisStatus](resources/js/components/temari/AnalysisStatus.tsx), so it carries the skeleton / retry states from the [[ai-pipeline]]. One exception, on an account's first day only: the composer sends [`firstRead`](app/Services/Run/Story/BriefingResult.php) when this athlete has never had a briefing narrated, and the card then says "temari is reading your first week…" through the same label slot the deferred recaps use ([TodaySession.tsx](resources/js/components/home/TodaySession.tsx)) instead of the usual silence a pending block renders. The flag costs no extra query — it comes back with today's row in the one read the composer already does. The briefing is a headline and a story: [BriefingMascotVoiceNarrator](app/Services/AI/Narrators/BriefingMascotVoiceNarrator.php) names its one `reading` first (`plan_reason`, `week_so_far`, `last_run`, `load`, `readiness`, `streak` or `pattern`; the post-run variant picks from `just_ran` plus a subset), then writes a `title` that names today's session with a hook specific to that day, never the bare "easy run, 30 minutes.", and a `body` of 120-180 words in one or two connected paragraphs, with what to watch folded into the story and at most five numbers across both. It is stored as `{title, body}` JSON through `NarrationContent`, so [AnalysisStatus](resources/js/components/temari/AnalysisStatus.tsx) draws the title as the serif italic headline and `SessionVoice` draws the body at the reading size (`narration`, capped at prose width), paragraph breaks kept. The Today block passes `AnalysisStatus` `foldAfterSentences`, so the headline and the first body sentence show and a `read more` / `show less` toggle ([FoldToggle](resources/js/components/temari/FoldToggle.tsx)), on the left of the generated stamp in the meta row, opens the rest in place (folded on every mount), the cited span working in both states; a one-sentence body has no toggle. The prompt's `SHAPE` block makes that first body sentence the day's verdict or advice, so the folded view carries it. A row without a title (everything stored before the redesign, and the rule-based and ceiling-clamp fallbacks) keeps the old rendering: the text is parsed on `\n\n`, the first paragraph leads and the rest follows as a compact `narration-dense` body. Both forms render the body through [renderNarration](resources/js/components/temari/Citation.tsx) rather than plain bold, so the briefing may point one span of its own prose at the session it is talking about: the prescription above carries `id="anchor-session-today"`, and clicking the cited words scrolls to it and rings it. The server drops a citation the plan does not back, and the client drops one this page draws no element for, so the affordance only ever appears when there is something to show. See [[citations-go-where-the-prose-already-points]].

The whole briefing object is assembled server-side by [BriefingComposer::compose](app/Services/Run/Story/BriefingComposer.php) — a single Analysis row, the daily voice (the featured-kartu voice that used to sit beside it was swept). It is its own [[ai-pipeline]] block with independent retry. The signals their prompts read come from the context builders in [[ai-narration-internals]]; the vibe that colours Temari's tone is [[vibe-and-mood]].

## Where the deep stats went

Home used to close on a `WeekStatsDisclosure` — a closed `Collapsible` holding a runs/km/TRIMP strip, the vital bars, and a last-run / condition pair. It is **deleted**. The week's own numbers fold into the plan card above (one card, planned against actual, rather than the same week stated twice), and the deep read moved to `/trends`, which is where someone goes to ask how training is going — see [[trends]].

`VitalBars`/`TrainingLoadCard` (the vibe/readiness/recovery bars and the fitness/fatigue/strain mini card that briefly lived on `/trends` under a range toggle) are **deleted**: the toggle-driven `load` section was replaced with three fixed comparisons, and nothing else read those two components. `formatSignedForm` moved out of the old `pages/Home/helpers.ts` to [resources/js/lib/formStatus.ts](resources/js/lib/formStatus.ts), Trends' own last reader.

`LastRunCard` went with the disclosure rather than moving: [[run-history]] and [[run-detail]] already answer "how was the last one", and Home's `load` prop lost its last reader with it.

The featured-kartu panel was cut — the prototype's Today screen draws no Kartu surface — and
with it `briefing.featuredCardId` / `briefing.featuredKartuVoice`. The
`briefing_featured_kartu_voice` narrator, its job, its agent tool and its enum case were then swept; they had kept
generating and billing for the deleted panel.

## Empty state

When `hasRuns` is false, the page renders `EmptyRunsState` alone — connect Strava and run, see [[strava-connect]]. That is the `no-runs` state, distinct from `no-past-match` above: a brand new account is not shown a verdict block it cannot fill.

## Notes / gotchas

- `pastYouTrend` is a **plain (eager) closure**, not `Inertia::defer()`, so the verdict is present at first paint rather than popping in after it. That is deliberate now that it is the page's hero — but it means the dashboard's response time includes the verdict. That used to be ~70 % of Home's server time, so the whole payload is now cached per runner per day and invalidated at ingest (see [[past-you-engine]]); only the first load of the day pays for it. The rebuild behind that cache still calls `TrainingLoad::ctlTrend`, which is **uncached** (`summary()` is cached, `ctlTrend()` is not). If the dashboard gets slower, look there first.
- The previous dashboard (`Today.tsx`), its hero banner and the standalone `PastYouTrendCard` were **deleted** in an earlier change; the shared helper module (`pages/Today/helpers.ts`, later `pages/Home/helpers.ts`) is **deleted**: most of it was emptied out — the week-range label, the weather/location formatters and the training-load hint/tone helpers all lost their last caller with the mini cards — and `districtFromLocation` was the last export left, with no caller. Git history has them.
- The weekly recap narrative lives on [[run-history]]/Feed and [[recaps]], not the dashboard.
- `hasRuns` is a boolean backed by an [`exists()`](app/Http/Controllers/DashboardController.php) query — the page reads it for one thing, whether the empty state is drawn. It replaced `recentRuns`, an eight-row, eight-column select the deleted last-run card needed and nothing read afterwards. `EmptyRunsState`'s post-connect poll names it in place of the old prop ([EmptyRunsState.tsx](resources/js/components/run/EmptyRunsState.tsx)).
- Every Temari voice block routes through the [[ai-pipeline]]; see [[data-model]] for `Analysis`, `WeeklySnapshot`, and `StoryLine`.
