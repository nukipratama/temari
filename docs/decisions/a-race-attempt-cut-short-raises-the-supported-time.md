---
title: A race attempt cut short raises the supported time
description: A run on a scheduled race day that covers at least half the race distance floors the supported time like a longer training run, projected with the athlete's own fall-off, unconfirmed and never lowering it.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-27
code_refs:
  - app/Services/Run/Metrics/VdotEstimator.php
  - app/Actions/Run/Metrics/ResolveHardEffortsAction.php
  - app/Services/Run/Plan/ComplianceScorer.php
  - resources/js/lib/raceGoal.ts
  - tests/Unit/Services/Run/Metrics/VdotEstimatorTest.php
---

# A race attempt cut short raises the supported time

**Status:** Accepted (2026-12-27). Issue #2949. Partly supersedes rule 4 of [[supported-race-time-from-recent-efforts]].

## Context

An athlete who stops a 10K attempt at 7 km got no credit for it. An unconfirmed run counts as an effort only when it set a record over essentially the whole run, and as a floor only when it covers the race distance. The supported time stayed on an older, slower 10K, and the training paces with it.

## Decision

1. **A run on a race day counts from half the distance.** In [VdotEstimator](app/Services/Run/Metrics/VdotEstimator.php) `floorRuns()`, a run on a race day joins the floor when it covers at least half the distance the estimate is read at. Any other day still needs the whole distance. An attempt that set a record at a shorter distance counts too, at that distance and time.
2. **A race day is a plan day.** It is a day planned as a race, or one whose race moved away after the athlete had run, so the attempt keeps counting once the race has a new date. Neither heart rate nor a Strava tag classifies the run, and the athlete is asked nothing.
3. **The projection is the cautious one.** A shorter run is projected as an effort is, by the slower of the VDOT equivalence and the athlete's own fall-off, from elapsed time, so stops count against it. A longer run is scaled as before.
4. **The rest of the floor is unchanged.** It never lowers the supported time or creates one alone, it is unconfirmed, and a rise from it is capped at 1.0 VDOT a week. The Race page names it, "based on your 7.0 km on dec 6".

## Evidence

- The power law was fitted to efforts of about 3.5 to 230 minutes, which covers these runs ([[coaching-evidence#Riegel1981]]). **Evidence-supported.**
- Predictions degrade with extrapolation ([[coaching-evidence#EmigPeltonen2020]]) and err most in slower recreational runners ([[coaching-evidence#VickersVertosick2016]]), which supports a distance limit and keeping the rise cap. Half the distance, the limit the `low_evidence` band uses, and the floor-only rule are **heuristics**.

## See also

- [[race-projection]], [[plan-periodizer]], [[a-moved-race-leaves-an-ordinary-day]]
