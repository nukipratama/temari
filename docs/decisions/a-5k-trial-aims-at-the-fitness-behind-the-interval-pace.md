---
title: A 5K trial aims at the fitness behind the interval pace
description: A 5K time trial's aim is the quality VDOT read at 5K, the fitness threshold and interval paces already use, so a slow 10K outside that recent short work no longer sets an easy aim; a 10K trial keeps the supported time.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-27
code_refs:
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Plan/TimeTrial.php
  - app/Services/Run/Metrics/VdotEstimator.php
  - tests/Unit/Services/Run/Plan/PlanInputsGathererTest.php
---

# A 5K trial aims at the fitness behind the interval pace

**Status:** Accepted (2026-12-27). Partly supersedes rule 6 of [[a-time-trial-every-six-weeks]].

## Context

The aim was the supported VDOT read at the trial distance. That VDOT is read at the race distance, so for a 10K goal one slow 10K set the aim of a 5K. An athlete whose confirmed 5K was 29:00 was asked for 30:01 eight weeks later, slower per km than a 7 km run of the week before.

## Decision

1. **A 5K trial aims at the quality VDOT.** [PlanInputsGatherer](app/Services/Run/Plan/PlanInputsGatherer.php) `timeTrialReadings()` reads `quality_vdot` at 5K. It is never below the supported VDOT, so the aim is never slower than before. Above it, the slowest of the newest recent short efforts (3 months, at most 10K) holds it down, so a slow 10K inside that window still sets the aim. It stops setting it once it is older than the window, or when it was never confirmed and confirmed results exist.
2. **A 10K trial keeps the supported time.** Reading a 5K's VDOT at 10K ignores the athlete's own fall-off and would ask for too much.
3. **The gate follows the aim.** A run still counts at the aim plus 5%, now a tighter pace, or on heart rate, or by the one ask.

## Evidence

- Predictions degrade with extrapolation ([[coaching-evidence#EmigPeltonen2020]]), so a recent short effort says more about a 5K than a 10K does. Using it as the aim is a **heuristic**.

## See also

- [[plan-periodizer]], [[supported-race-time-from-recent-efforts]]
