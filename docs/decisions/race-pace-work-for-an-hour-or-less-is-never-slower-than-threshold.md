---
title: Race-pace work for an hour or less is never slower than threshold
description: When a goal takes an hour or less, stepping-stone work runs at the stepping-stone pace or the athlete's threshold pace, whichever is faster, and never faster than the goal pace.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-27
code_refs:
  - app/Services/Run/Plan/RaceAmbitionAssessor.php
  - app/Services/Run/Plan/GoalPaceWork.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Metrics/TrainingPaceCalculator.php
  - resources/js/components/race/SteppingStoneCard.tsx
  - tests/Unit/Services/Run/Plan/RaceAmbitionAssessorTest.php
---

# Race-pace work for an hour or less is never slower than threshold

**Status:** Accepted (2026-12-27). Issue #2949. Partly supersedes the pace rule of [[a-stepping-stone-for-an-unsupported-goal]] and [[an-ambitious-goal-trains-at-the-stepping-stone-and-rehearses-the-goal]].

## Context

The stepping stone comes from the supported time at the race distance, and threshold pace from the quality VDOT, which a recent short effort can set higher. For an athlete with a fast 5K and one slow 10K, race-pace work for a 10K under an hour came out slower than their own threshold pace, the pace they could race for an hour.

## Decision

1. **Threshold is the slowest pace.** For an `ambitious` or `unsupported` goal of an hour or less, the stepping-stone pace is the faster of the 3% pace and the threshold pace, and never faster than the goal pace ([RaceAmbitionAssessor](app/Services/Run/Plan/RaceAmbitionAssessor.php) `steppingStonePace()`). A longer goal and an on-track goal are unchanged.
2. **One pace everywhere.** The assessor sets it, so the Race card, goal-pace sessions and fast finishes read the same number.
3. **The stepping-stone time stays at 3%.** It is the edge of on track and the target the card offers, so the pace on the card can be faster than the time divided by the distance.
4. **At goal pace it is goal-pace work.** When the pace reaches an ambitious goal's own pace, the session carries no separate close and is labelled goal pace.

## Evidence

- Daniels defines threshold as the pace of about an hour's race ([[coaching-evidence#Daniels2014]]), so a shorter race is run faster than it. Using it as a limit, and the one-hour cut-off, are **heuristics**.

## See also

- [[plan-periodizer]], [[race-projection]], [[coaching-evidence]]
