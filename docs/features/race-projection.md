---
title: Race — goal race and Riegel projection
description: The first user-authored object in the app — a race the user is training for and a fitted-Riegel finish-time projection
tags: [feature, run]
status: living
reviewed: 2026-12-24
code_refs:
  - app/Models/RaceGoal.php
  - app/Http/Controllers/RaceController.php
  - app/Http/Requests/StoreRaceGoalRequest.php
  - app/Services/Run/Plan/RaceGoalService.php
  - app/Services/Run/Plan/RaceOutcomeService.php
  - app/Services/Run/Plan/RaceAmbitionAssessor.php
  - app/Services/Run/Plan/RaceAmbition.php
  - app/Http/Controllers/RaceOutcomeController.php
  - app/Http/Controllers/RaceKeptController.php
  - app/Services/Run/Plan/LongRunReach.php
  - app/Services/Run/Plan/ForecastStore.php
  - app/Jobs/Run/PrepareForecastJob.php
  - resources/js/components/race/RaceOutcomeCard.tsx
  - resources/js/components/plan/PlanRaceCard.tsx
  - app/Services/Run/Metrics/RiegelProjector.php
  - app/Services/Run/Metrics/TrainingLoad.php
  - app/Services/Inertia/GamificationProps.php
  - resources/js/components/race/RaceDuel.tsx
  - resources/js/components/race/RaceResultHero.tsx
  - resources/js/components/race/SteppingStoneCard.tsx
  - resources/js/components/race/LongestRunCard.tsx
  - resources/js/components/race/RacePacingCard.tsx
  - resources/js/components/pacing/PacingSetter.tsx
  - resources/js/lib/raceGoal.ts
  - resources/js/components/trends/RaceLine.tsx
  - app/Http/Controllers/TrendsController.php
  - resources/js/components/race/RaceGoalForm.tsx
  - resources/js/pages/Race.tsx
  - resources/js/components/race/RaceSkeleton.tsx
---

# Race — goal race and Riegel projection

The first genuinely user-authored object in the app: a race the user is training for, entered on [Race.tsx](resources/js/pages/Race.tsx) at `/race` and served by [RaceController](app/Http/Controllers/RaceController.php). The page paints its heading, the plan link and (through the eager `has_race` flag, `closed_race` and, with no race active, `past_races`) the no-race state at once; `race`, `projection`, `pacing`, `longest_run` and, with a race active, `past_races` are `Inertia::defer()` closures that arrive in one follow-up request, and the slower `later_race` in its own, behind [RaceSkeleton](resources/js/components/race/RaceSkeleton.tsx), so the ambition assessment and the Riegel projection stay off the first response. The outcome matcher runs on it only for `closed_race`: with no race active and the latest one closed, still pending and at most a week past.

## Naming: "Race", not "Goal"

A `GoalResolver` already meant something else entirely when this feature landed: a config-driven accessory-unlock progress catalog, since removed with the rest of the unlock system. Introducing a second "goal" concept would have collided in the UI. **The user-facing name for this feature is "Race"** — route, controller, page, nav copy. The DB/model layer still says "goal" ([RaceGoal](app/Models/RaceGoal.php), `race_goals` table) since that's an implementation detail invisible to users. The two features were always separate, and the catalog that forced the naming call is gone; see [[gamification]].

## Schema: one active race, history retained

`race_goals` has no `unique(user_id, ...)` constraint — that shape only fits "at-most-one-ever" (like `personal_records`' `unique(user_id, category)`), not "at-most-one-active-but-keep-history". Instead, a nullable `completed_at` marks a row inactive, and "one active per user" is enforced at the application layer by [RaceGoalService](../../app/Services/Run/Plan/RaceGoalService.php), under the athlete's row lock. The row is the event: with a race active the form submits an explicit `intent`. `update` (the default) revises that row in place, so a new target or a postponed date keeps the race and its season; `new` retires it and inserts another, which starts a new season. Every creation, revision, postponement, replacement, cancellation and outcome appends a [RaceGoalChange](../../app/Models/RaceGoalChange.php) row, so past dates and targets stay on record ([[a-race-event-keeps-its-season]]). For seven days after race day the closed race can still be moved: the `closed_race` prop gives it to the form, which asks for the same `intent`, and `update` reopens it while its outcome is pending and no race-day run matches its distance ([[a-new-date-within-a-week-reopens-a-closed-race]]). While a race still active was already run (`race.ran`), "edit race" opens the form on `new`; an offer on the page still opens it on `update`.

## Outcome, ambition and support

A passed date is not participation. `plan:close-finished-races` retires the row and leaves its `outcome` `pending`; `race:ask-outcome` asks the next morning, and the Race page asks in its hero when no race is ahead ([RaceResultHero](../../resources/js/components/race/RaceResultHero.tsx)) and lists the other passed races with [RaceOutcomeCard](../../resources/js/components/race/RaceOutcomeCard.tsx): confirm the matched run ([RaceOutcomeMatcher](../../app/Services/Run/Plan/RaceOutcomeMatcher.php), 10% distance tolerance, closest then longest), enter a time, or mark it not run. Plan asks the same question inline ([PlanRaceCard](../../resources/js/components/plan/PlanRaceCard.tsx), see [[plan-periodizer]]). `POST /race/{race}/outcome` ([RaceOutcomeController](../../app/Http/Controllers/RaceOutcomeController.php)) records it through [RaceOutcomeService](../../app/Services/Run/Plan/RaceOutcomeService.php), reopenable at any time ([[a-race-outcome-is-confirmed-not-assumed]]). The `race` prop also carries `ambition` (the stated target beside the supported time and pace, banded on track / ambitious / unsupported, or `low_evidence` when the qualifying evidence covers under half the race distance, in which case the prescribed time is the slower of target and supported ([RaceAmbitionAssessor](../../app/Services/Run/Plan/RaceAmbitionAssessor.php), [RaceAmbition::prescribedTimeSec()](../../app/Services/Run/Plan/RaceAmbition.php), [[race-ambition-is-shown-and-capacity-is-prescribed]], [[one-race-model-drives-the-plan]]), `support` (road or general maintenance beyond the marathon, [[road-preparation-ends-at-the-marathon]]) and `history`; the stable TypeScript shapes are in [inertia.ts](../../resources/js/types/inertia.ts).

## Riegel projection: fitted, not assumed

[RiegelProjector](app/Services/Run/Metrics/RiegelProjector.php) projects a finish time for the race distance from Riegel's formula, `T2 = T1 * (D2/D1)^exponent`, but fits the exponent from the athlete's own [PersonalRecord](app/Models/PersonalRecord.php) rows via log-log linear regression instead of assuming the population-average 1.06.

`personal_records` holds at most 11 rows per user (6 distance categories + 5 effort-window categories, `unique(user_id, category)`, no time-series) — a thin sample is the *common* case, not an edge case:

- **0 usable PRs** → no projection (nothing to anchor to).
- **1 usable PR** → falls back to the default 1.06 exponent, anchored on that one PR, with the widest uncertainty band the projector ever produces.
- **≥2 usable PRs** → fits both the exponent and intercept via log-log regression, clamped to `[1.0, 1.30]` ([MIN_EXPONENT](app/Services/Run/Metrics/RiegelProjector.php)) so a noisy 2-point fit can't extrapolate into a physiologically meaningless slope. Efforts shorter than 210 s (3.5 min) are excluded from the fit ([MIN_EFFORT_SEC](app/Services/Run/Metrics/RiegelProjector.php)).

The projection is no longer shown on the Race page or Trends; only the race form's typed-goal warning reads it ([[the-race-page-sets-the-target-beside-supported-time]]). It does not drive planning either: a projection slower than the goal adds no quality session, and race-day pace comes from the athlete's supported fitness ([[one-race-model-drives-the-plan]]).

The uncertainty band (`low_sec`/`high_sec`) widens as the sample thins — see `HALF_WIDTH_BY_SAMPLE` in the projector — so the UI never claims false precision from one or two data points.

## The fit reads the current block, not the whole record

`personal_records` has no time-series, so a category keeps whichever record was set last — a spring 10 km can still be on file after an autumn block has moved the athlete well past it. Regressing today's shape against those rows fits the exponent to a fade that has since been trained out: for one athlete a stale spring set pulled the fitted exponent to 1.1075 and the 10 km projection to 64:21, against 57:49 from their current block alone, which was enough for [PlanAdapter](app/Services/Run/Plan/PlanAdapter.php) to keep prescribing an extra quality session every week, until [[one-race-model-drives-the-plan]] took Riegel out of planning.

`RiegelProjector::RECENT_MONTHS` (4) bounds the fit on `set_at`, as of the projection date. Fewer than two records survive that window and the fit falls back to the whole record rather than dropping to a single-PR default — a thin recent sample is worse evidence than a complete stale one. The chosen window travels with the payload as `window` (`recent` / `all`), beside the sample size.

Effort-window PRs (`Best5Min` etc.) store a **pace** (sec/km), not elapsed time — `RiegelProjector` converts each to a `(distance, time)` pair (`distance_m = window_sec / pace_sec_per_km * 1000`, `time_sec = window_sec`) before fitting alongside distance-category rows.

This is deliberately **not** reconciled with [VdotEstimator](app/Services/Run/Metrics/VdotEstimator.php), which solves training-pace prescription (a `min()` reduction across PRs), not race-time projection — different questions, no shared math.

## The page: target against supported time

With a race ahead the page opens on [RaceDuel](resources/js/components/race/RaceDuel.tsx), a dark `EffortHero` with the race's name, day and days to go. "your target" faces `race.ambition.supported_time_sec`, the VDOT race equivalent the plan trains at, both set at one size that shrinks to fit times over an hour at 320px. The right label reads "on track for" only when the band is on track and the supported time is not behind the target ([supportedEyebrow()](resources/js/lib/raceGoal.ts)), and "supported" otherwise. A line from slower to faster puts Temari at the supported time and a mark at the target, with the gap in words under it; a low-evidence comparison draws no line. One sentence from [ambitionNote()](resources/js/lib/raceGoal.ts) says what the comparison means, and the small line under it names the band and the effort it rests on, "ambitious · based on your 5K on aug 26" ([ambitionBand()](resources/js/lib/raceGoal.ts), [supportedBasisLine()](resources/js/lib/raceGoal.ts)). With no supported time the hero shows the target alone in a dotted ring, with the honest limit. Why this shape: [[race-and-profile-lead-with-one-comparison-each]], [[the-race-page-sets-the-target-beside-supported-time]]. How the supported time is computed: [[supported-race-time-from-recent-efforts]].

**Race day** turns the hero lime and shows the target alone, with the distance and the pace it takes. The pacing row below is open; the stepping stone stays closed.

**With no race ahead** the page opens on the newest passed race that is unanswered or has a result ([RaceResultHero](resources/js/components/race/RaceResultHero.tsx)): "is this your race?" over the matched run's time, "how did it go?" when no run matches, then the result against the target with "set your next race". Older races are rows below, and "wrong result?" reopens an answer. With no such race it is a dotted ring and "set a race".

**A stepping stone for an unsupported or ambitious goal.** Only when the band is unsupported or ambitious, a row under the hero that opens on a tap, [SteppingStoneCard](resources/js/components/race/SteppingStoneCard.tsx), shows the stepping-stone time and its pace per km: the supported time × 0.97, rounded to whole seconds, the edge of on track ([RaceAmbitionAssessor::steppingStoneTimeSec()](app/Services/Run/Plan/RaceAmbitionAssessor.php)). The pace is threshold pace instead when that is faster and the goal takes an hour or less, so it can be faster than the time implies ([[race-pace-work-for-an-hour-or-less-is-never-slower-than-threshold]]). An ambitious goal's line says the time is 3% faster than the supported time and the next step to the goal, under the race-pace work's pace. An unsupported goal's says that training uses paces in reach and race day still runs the target, with buttons to take this time as the target, pick a later race, or keep the target. It is recomputed with the supported time, carried as `stepping_stone_time_sec` and `stepping_stone_pace_sec_per_km` on `race.ambition` (null for every other band), and never rewrites the stated goal. Why: [[a-stepping-stone-for-an-unsupported-goal]], [[race-specific-sessions-name-the-pace-they-run-at]].

**The longest run before race day.** When it stays under 90% of the race, [LongestRunCard](resources/js/components/race/LongestRunCard.tsx) says how far it gets and offers a race day that lets it get all the way. [LongRunReach](app/Services/Run/Plan/LongRunReach.php) measures it for races below the marathon while the season isn't holding its increases, which `isMeasured()` tells before any forecast runs. It reads the distance from `PlanForecast::following()` and looks for the day by planning toward later ones. That search is too long for a page load, so [PrepareForecastJob](app/Jobs/Run/PrepareForecastJob.php) runs it ahead of the page (when is in [[plan-periodizer]]) and [ForecastStore](app/Services/Run/Plan/ForecastStore.php) keeps the answer; until there is one for the plan as it stands, `later_race` is `pending`, the card keeps its skeleton and the page asks again a second after each reply, for up to two minutes. From the taper on it says it is too late to add more, and race week carries no offers. The buttons of both cards open the race form filled in, so a change always goes through `POST /race`. "Keep" posts to `/race/{race}/kept` ([RaceKeptController](app/Http/Controllers/RaceKeptController.php)), which stores `target_kept_at` or `date_kept_at` until the date or target changes. Why: [[a-goal-out-of-reach-is-said-with-a-way-forward]].

**Pacing per km.** [RacePacingCard](resources/js/components/race/RacePacingCard.tsx) is a row naming the first and last km's pace, closed until tapped, and open already on race day. Inside is setter A, [PacingSetter](resources/js/components/pacing/PacingSetter.tsx): a slider from "start slower" through "even" to "start faster" in 0.5% steps, labelled with the spread ("−0.5%"), over the halves ("30:35 / 30:25") and one bar per km, the last one the partial km, with its target pace. The deferred `pacing` prop ([RacePresenter::pacing()](app/Services/Run/Plan/RacePresenter.php)) carries the race's position (the default where none is set), `editable` ([RaceGoal::takesPacing()](app/Models/RaceGoal.php): through race day until the result is recorded) and every position's splits ([PlanRenderer::splitsByPosition()](app/Services/Run/Plan/PlanRenderer.php)), so dragging previews each position without a request and without a TypeScript copy of the engine. Moving the slider off the saved position shows save and cancel: save sends `PATCH /race/{race}/pacing`, reloading only `pacing` and the flash, cancel returns to the saved position, the slider and both buttons lock while a save is in flight, and leaving the page drops an unsaved change; a refusal (the race is over, the demo account) shows under the slider and the slider returns to the saved position. Once the race is over the card shows the splits to read ([PacingSplits](resources/js/components/pacing/PacingSplits.tsx)). The map stays out of `RacePresenter::present()`, which the race-outlook agent tool also reads. Why the slider reaches ±3% and starts at −0.5%: [[race-pacing-ramps-within-three-percent-of-even]]. The narrators read the saved position too: on a race day or a time-trial day shown as written, `get_planned_sessions` ([PlanContextTool](app/Services/AI/Agent/Tools/PlanContextTool.php)) carries `pacing_plan` ([PlanRenderer::pacingForNarration()](app/Services/Run/Plan/PlanRenderer.php): the strategy by name, its spread as a magnitude, the first, last and every km pace), so the briefing names the strategy with its first and last km and the post-run speech reads the run's km splits against the planned paces.

Trends names the race in one line that opens this page ([RaceLine](resources/js/components/trends/RaceLine.tsx)), and draws the supported time across the race's season from the daily trend snapshots ([[trends]], [[supported-time-history-from-daily-trend-snapshots]]).

Under the rows, a line holds "edit race" and a quiet ember "clear race". "edit race" expands [RaceGoalForm](resources/js/components/race/RaceGoalForm.tsx) inline, collapsed by default; with a race set it first asks "Update this race" (the default, distance held) or "Add a new race" (a blank form that posts `intent: new`). A save that would rebuild the plan (a new race, or a changed date or goal time, the same test `RaceController::store` makes) asks first in a `TemariNudgeModal`; a name-only edit saves straight away. A successful save collapses it again, and reopening remounts it on the saved values. A rejected save keeps the form open with each server message beside its field (date, distance, goal time, name, intent), as onboarding does. "clear race" confirms through the concerned-pose `TemariNudgeModal` before `DELETE /race`, which retires the race and regenerates the plan onto its self-scaled arc. With no race ahead, "set a race" expands the same form. The shared demo account can't change its race: `POST /race`, `DELETE /race` and `POST /race/{race}/outcome` carry `block-demo-writes`, and the save, clear and outcome controls open [DemoBlockedModal](resources/js/components/DemoBlockedModal.tsx) with race copy instead.

## No fitness trend here any more

`/race`'s 90-day CTL chart was cut: the prototype draws that chart once, on Trends. Trends' panel was built on `LineChart` directly rather than reusing `CtlTrendChart`, which left that component with no consumer at all, so it was swept. [TrainingLoad::ctlTrend()](app/Services/Run/Metrics/TrainingLoad.php) still feeds the long-term load line in Trends' hero — see [[trends]] and [[training-load-metrics]] for the full CTL/ATL engine.

## Sharing and cache busting

The active race is shared app-wide via `activeRace` in [GamificationProps](app/Services/Inertia/GamificationProps.php), deliberately thin (no projection math on every page load — that's computed only on `/race` itself). Cached per user behind [SharedPropCacheKey::ActiveRace](app/Support/SharedPropCacheKey.php), busted on every `RaceGoal` write via its `saved`/`deleted` model hooks, plus an explicit post-commit bust in `RaceGoalService` (the same pattern as `AccessoryController::equip()` — the model hook alone fires mid-transaction, before commit, which could let a concurrent read re-cache stale state).
