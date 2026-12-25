---
title: The weeks ahead are a forecast of following the plan
description: Plan shows each future week at the size the engine will ask for once the weeks before it are run as planned, marked as a forecast. No second figure for running more.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-17
code_refs:
  - app/Services/Run/Plan/PlanForecast.php
  - app/Services/Run/Plan/PlanProjection.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/AnchorGrowth.php
  - resources/js/components/plan/WeeksList.tsx
  - tests/Unit/Services/Run/Plan/PlanForecastTest.php
---

> **Partly superseded (2026-12-18) by [[the-peak-week-goal-is-sized-by-the-forecast]].** The peak-week season goal now takes its target from this forecast, once; the other season goals and the Profile season card keep their own figures.

> **Superseded fact (2026-12-19):** next week's day that a set run-too-hard drop names is now shown as Monday will plan it, so a pending drop no longer leaves next week's day rows above its forecast (see [[plan-periodizer]], "The week warns before it costs").

> **Superseded fact (2026-12-25):** answers are now cached under a fingerprint of the rows they were worked out from, so a run or an edit is a new key and never finds the old answer; storing the forecast in the plan's own rows stays rejected.

# The weeks ahead are a forecast of following the plan

**Status:** Accepted (2026-12-17). Decision #2685, built in #2692.

## Context

Future weeks were sized once, as of the season's start. That leaves out the long run climbing under the 110% cap, a comeback's steps, growth after three steady weeks and quality days lengthened for their session. The plan grew and the page said it wouldn't. Peak week in km, for made-up runners simulated through the engine:

| Runner | Shown | Asked when followed |
|---|---|---|
| back from a break, 10K, 3 runs | 11.5 | 19.8 |
| 10 km a week, 10K | 12.2 | 18.6 |
| 26 km a week, 10K | 32.3 | 33.0 |
| 32 km a week, half | 41.3 | 48.3 |
| 45 km a week, marathon | 63.1 | 65.4 |

## Decision

**1. A future week shows what the engine will ask for if every week before it is run as planned,** under a "forecast" heading. This week and the weeks behind keep their own figures.

**2. No second sizing model.** [PlanForecast](app/Services/Run/Plan/PlanForecast.php) goes Monday by Monday through the regeneration's own season, growth, gathering and planning code. Each service's `reading()` points that code at a [PlanProjection](app/Services/Run/Plan/PlanProjection.php), the rows, weeks and runs the athlete would have by then, held in memory.

**3. It writes nothing** and loads after the page paints.

**4. What it assumes:** fitness stays as it is today, every session lands, easy running stays easy, and increases held for unscored load are released by next week.

## Rejected

- **A higher figure for running more than planned** (owner choice). At 10% more it moved a returning runner's peak week by under 1 km and a marathon runner's not at all, and had a half runner on about 63 km a week against 48. The "to grow" line of [[the-plan-explains-its-size-in-fixed-wording]] already says what makes the plan grow.
- **Storing the forecast at regeneration:** a run or an edit during the week would leave it stale.
- **Planning ahead in a transaction that is rolled back:** real writes, locks and events on a page load.

## Consequences

- A missed week, a hot week, a readiness ease or new fitness moves the real week away from its forecast. The next load forecasts again from there.
- The day rows of a future week are still sized from today, so they can add up to less than its forecast. The open week says so when the gap reaches half a km.
- The season goals' targets and the Profile season card keep the season-start figures.

## See also

- [[plan-periodizer]]
- [[the-anchor-grows-after-three-steady-weeks]]
