---
title: A recovery week takes its cut from the long run
description: The 110% single-run cap no longer hides a recovery or taper week's cut. A recovery week's long run may reach 65% of that cap and a taper week's 80%, while the easy runs keep their thirty minutes.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-17
code_refs:
  - app/Services/Run/Plan/PhaseSchedule.php
  - app/Services/Run/Plan/SegmentGenerator.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Services/Run/Plan/LongRunBuildUp.php
  - tests/Feature/Plan/RecoveryWeekAndQualityDayPlanTest.php
---

# A recovery week takes its cut from the long run

**Status:** Accepted (2026-12-17). Decision #2683, built in #2690. Closes the first consequence of [[only-the-long-run-reaches-for-the-race-distance]]. Partly supersedes point 1 of [[trial-weeks-and-eased-taper-days-sit-outside-the-floor]].

## Context

A recovery week multiplies the baseline by 0.65. The long run is then the smaller of that and 110% of the longest recent run. Once a race pulls the baseline up, 0.65 of it can still be above the 110% cap, so the long run stayed level with the build weeks, or grew. Taper weeks did the same when recent long runs were short.

## Decision

**1. The cut comes off the 110% cap too** ([PhaseSchedule::longRunCapShare()](app/Services/Run/Plan/PhaseSchedule.php)). A recovery week's long run reaches at most 65% of that cap, and a taper week's at most 80%, the mildest step of the taper. When the week's own multiplier already cuts deeper, nothing changes.

**2. Only the long run is cut.** Easy runs keep the thirty-minute floor and the long run keeps its own, 1.25 times that. A recovery week carries no quality session, as before.

**3. A race block's other days keep their size.** The volume-floor solve does not see the cut, so the block can average under the floor by what it takes off. With no race, the solve does see it, and the build weeks carry the difference so the cycle still averages the anchor ([[a-goal-less-cycle-solves-under-the-session-caps]]).

**4. The season's long-run goal sees it** ([LongRunBuildUp](app/Services/Run/Plan/LongRunBuildUp.php)). A recovery week no longer sets a new longest run, so a runner builds one step less per recovery week.

## Why

- *Heuristic:* every fourth week is lighter. Building 10% week after week is untested ([[coaching-evidence#Frandsen2025]]), so the recovery week has to be a real one.
- *Evidence-supported:* a taper cuts volume by 41–60% ([[coaching-evidence#Bosquet2007]]). A longest-ever run in its first week works against that. *Heuristic:* the 80%.

## Rejected

- **Dropping a run, or easy runs under thirty minutes:** settled in #2683.
- **Storing each taper week's exact share on the row:** a new column, for a difference that only shows while the 110% cap binds.
- **Letting a race block's other days make up the cut:** lengthens the easy days of every build week.

## Consequences

- While every run sits on its floor, a recovery week is as long as a base week. That lasts until the long run grows.
- A two-run marathon or ultra runner just above the floor can still have a recovery week 0.1–0.2 km heavier than the week before, because a thirty-minute easy run replaces a shorter tempo.

## See also

- [[a-quality-day-is-long-enough-for-its-session]]
- [[plan-periodizer]]
