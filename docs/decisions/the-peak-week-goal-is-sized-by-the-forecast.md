---
title: The peak-week goal is sized by the forecast, once
description: A race season's "Run your peak training week" goal takes its target from the forecast's biggest week when it is created, in a queued job, and never moves after. Goals that opened on the season-start figure are reset once unless already reached.
tags: [decision, run, plan, gamification]
status: accepted
reviewed: 2026-12-18
code_refs:
  - app/Services/Run/Plan/SeasonService.php
  - app/Jobs/Run/FreezePeakWeekGoalJob.php
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/PlanForecast.php
  - app/Models/SeasonGoal.php
  - database/migrations/2026_12_18_000005_add_target_frozen_at_to_season_goals_table.php
  - tests/Unit/Jobs/Run/FreezePeakWeekGoalJobTest.php
---

# The peak-week goal is sized by the forecast, once

**Status:** Accepted (2026-12-18). Decision in #2702. Partly supersedes the goal sizing in [[the-block-opens-on-a-computed-date]], the season-goal consequence of [[the-weeks-ahead-are-a-forecast-of-following-the-plan]] and the goal note in [[a-quality-day-is-long-enough-for-its-session]].

## Context

`season_peak_weekly_km` was sized from the season's start, which leaves out the long run building up, comeback steps, growth after steady weeks and lengthened quality days. A low-volume runner could complete their "peak week" goal long before their peak week. [[the-weeks-ahead-are-a-forecast-of-following-the-plan]] already works out what each week ahead will really ask for.

## Decision

**1. The target is the forecast's biggest week ahead, set once, then frozen** (owner choice). [SeasonService::freezePeakWeekGoal()](app/Services/Run/Plan/SeasonService.php) writes it and stamps `season_goals.target_frozen_at`; a stamped goal is never touched again. This keeps the rule in [[the-anchor-grows-after-three-steady-weeks]] that goal targets keep the figures they opened with.

**2. The forecast runs in a queued job, never in a page load.** `ensureCurrent()`, which a Plan page load calls, no longer creates the goal. After a regeneration writes the plan, [Periodizer](app/Services/Run/Plan/Periodizer.php) asks `SeasonService::awaitingPeakWeekTarget()` (one query) and queues [FreezePeakWeekGoalJob](app/Jobs/Run/FreezePeakWeekGoalJob.php), which settles the season as a Plan page load does, then forecasts. The goal appears once that job has run, at the first regeneration on or after block open.

**3. Goals that opened on the season-start figure are reset once** (owner choice). The migration adds the column with no stamp, so each such goal in a current season is picked up by the same job at its runner's next regeneration. A goal already reached keeps its target and is stamped, so it never reopens; any other takes the forecast's figure. A runner partway through can see their percentage drop, accepted before launch.

**4. No week left ahead, no new goal.** A race season opened in race week has no week to forecast, so it gets no peak-week goal; an older goal in that spot keeps its figure.

## Rejected

- **Following the forecast:** always matches Plan, but the goal can move while the runner works toward it.
- **Leaving it:** too easy to reach for low-volume runners.
- **Forecasting inside `ensureCurrent()`:** about 0.4 s on a page load, and on the day a season opens there is no plan yet to follow.
- **A one-off reset command:** someone has to remember to run it, and the job already sizes new goals by the same rule.

## See also

- [[the-weeks-ahead-are-a-forecast-of-following-the-plan]]
- [[features/gamification]]
