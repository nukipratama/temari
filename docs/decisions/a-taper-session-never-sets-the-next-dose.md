---
title: A taper session never sets the next dose
description: Quality progression skips Taper sessions and reads the last session before them, and a too-hard verdict steps a dose down to the session's minimum, never to zero.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-27
code_refs:
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Plan/IntensityPrescriptionResolver.php
  - tests/Feature/Plan/RacePostponementPlanTest.php
---

# A taper session never sets the next dose

**Status:** Accepted (2026-12-27). Issue #2948. Extends rule 3 of [[peak-carries-over-from-build]].

## Context

A race that moves after its taper has started sends the plan back to Peak ([[a-race-moved-past-its-taper-rebuilds-a-week-before-tapering-again]]). Progression then read the newest session, a taper one cut on purpose to about half ([[a-taper-keeps-goal-pace-intensity-and-halves-its-dose]]). If that was the 8-minute minimum and was run too hard, one rep less fell under the minimum and the day went easy. An easy day leaves nothing to progress from, so quality stayed at zero until the taper session was six weeks old. An athlete with no history got more work.

## Decision

1. **Progression skips Taper.** [PlanInputsGatherer](app/Services/Run/Plan/PlanInputsGatherer.php) `recentPrescriptions()` reads the last eligible session outside a Taper week, for every family. A Taper dose still follows the last session before the taper and its phase target, but a too-hard taper session no longer steps the next one down.
2. **A step-down stops at the minimum.** In [IntensityPrescriptionResolver](app/Services/Run/Plan/IntensityPrescriptionResolver.php) `progressed()`, a too-hard verdict never goes under two reps or ten minutes. At the minimum, the day's reason says the dose is held. This also covers threshold tempos and the marathon's race Tempo and race Long, whose Peak work is one block: a too-hard session used to remove the next, and now leaves ten minutes.

The weekly hard-minute ceiling, the hard-day budget, readiness, and the session a too-hard week drops can still make the day easy.

## Evidence

- A taper cuts volume while keeping intensity ([[coaching-evidence#Bosquet2007]], [[coaching-evidence#Wang2023]]), so its dose is not a reading of capacity. **Evidence-supported.**
- An insufficient stimulus loses adaptation within weeks ([[coaching-evidence#MujikaPadilla2000a]]). **Evidence-supported.**
- The minimum as the floor is a **heuristic**.

## See also

- [[plan-periodizer]], [[coaching-evidence]]
