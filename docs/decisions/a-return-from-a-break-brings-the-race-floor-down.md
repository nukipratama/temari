---
title: A return from a break brings the race floor down
description: When a race season's return from a break starts, or a race floor is set during one, the floor is the trailing mean the anchor reads, not the twelve-week mean that still counts the weeks before the break; the return steps then lift the level.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-19
code_refs:
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - tests/Unit/Services/Run/Plan/SeasonServiceTest.php
---

> **Partly superseded (2026-12-19) by [[a-return-from-a-break-follows-its-steps-from-a-held-level]].** A race season opened during a return now takes the lower of the trailing mean and the return's anchor as its floor, because the anchor no longer includes the trailing mean once a return is under way. So a runner who outran the steps no longer lifts the level through the trailing mean. A floor set when a return starts is still the trailing mean.

# A return from a break brings the race floor down

**Status:** Accepted (2026-12-19). Decision #2754. Partly supersedes rule 7 of [[a-return-from-a-break-ramps-back-to-the-established-level]] and rule 1 of [[a-race-block-never-prescribes-below-habit]].

## Context

A race season's level is the larger of its anchor and its volume floor (`Season::levelKm()`). The floor is the plain twelve-week actual mean, frozen when the season opens. A runner coming back from a break still has the weeks before the break in that window, so the floor sits near the established level the return is meant to climb back to.

Measured on a test athlete (12 weeks at 30 km, a 4-week break at 2 km, a 10K season opened on the Monday after): the return set the anchor to 15 km, half the established level, as [[a-return-from-a-break-ramps-back-to-the-established-level]] prescribes. The floor stayed at 20.67 km, so the block was sized from 20.67 km, the first step skipped. The next same-day `SeasonService::ensureCurrent()` read the runner's 9 km trailing mean as a collapse against the 15 km anchor and dropped the floor to 9 km, so two calls on one day gave two different blocks.

## Decision

**While a return from a break is under way, a race season's volume floor is the trailing mean** (`round(trailingWeeklyVolumeKm, 2)`, the trimmed mean of the last six weeks and the same value the collapse rule writes), not the twelve-week mean:

- when a return starts on a race season ([SeasonService::rampBackFromBreak()](app/Services/Run/Plan/SeasonService.php)), whether the season has just opened, has just been retargeted by a race, or is mid-season;
- when a race season opens, or a season is retargeted to a race, while a return, carried from the season before or started by the season being retargeted, is still under way ([SeasonService::ensureCurrentLocked()](app/Services/Run/Plan/SeasonService.php)).

The return steps then set the level, through the anchor. The floor and the anchor grow together again afterwards, as [[the-anchor-grows-after-three-steady-weeks]] already does for a race season.

**Why.** [[a-race-block-never-prescribes-below-habit]] sets the floor at the athlete's habit and already brings it down after a collapse, "because the weeks it averaged no longer describe the athlete". Weeks before a break are such weeks. Daniels' return-from-time-off table, which the return follows, starts a 1–8 week break at 33% or 50% of the established level ([[coaching-evidence#Daniels2014]], [[coaching-evidence#Daniels2022]]). A floor near that level would cancel the first steps. No new number is introduced: the floor takes the trailing mean the plan already computes.

## Consequences

- A second `ensureCurrent()` the same day leaves a race season opened during a break unchanged, floor and level included.
- During a return the floor never binds over the anchor, which is at least the trailing mean.
- A runner who outran the steps still lifts the level through the trailing mean, which is part of the anchor.
- `SeasonService::returnProgress()` still allows for a floor above the first steps: the trailing mean can sit above a 33% step.
