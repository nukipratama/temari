---
title: Only the long run reaches for the race distance
description: The half-the-week cap on the long run is dropped. The 110% single-run cap stages it toward the race distance, while the other days of a race block keep the size that cap gave them.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-17
code_refs:
  - app/Services/Run/Plan/LongRunCap.php
  - app/Services/Run/Plan/LongRunBuildUp.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Services/Run/Plan/SegmentGenerator.php
  - app/Services/Run/Plan/PlanRenderer.php
  - app/Services/Run/Plan/SeasonService.php
  - tests/Feature/Plan/LongRunOwnLimitPlanTest.php
---

> **Partly superseded (2026-12-17) by [[a-recovery-week-takes-its-cut-from-the-long-run]].** A recovery week's long run now drops while the 110% cap binds, so the first consequence below no longer holds.

> **Fact update (2026-12-18) by [[a-goal-out-of-reach-is-said-with-a-way-forward]].** The message about a race distance out of reach reads the forecast, not `LongRunBuildUp`.

# Only the long run reaches for the race distance

**Status:** Accepted (2026-12-17). Decision #2682, built in #2689. Partly supersedes the half-the-week cap in [[plan-volume-anchors-on-weekly-mean]], [[a-race-block-never-prescribes-below-habit]], [[recent-single-run-cap-stages-long-run-progression]] and rule 4 of [[an-easy-run-lasts-at-least-thirty-minutes-and-easy-days-share-the-week-evenly]].

## Context

The long run was capped at half the season's anchor week. It was a share rule, not a safety rule. The thirty-minute floors can lift the real week well above a low anchor, so a runner anchored near 8 km a week was held to about 4 km while running 12 km. Every week of the block came out the same, and a 10K plan never got near 10 km.

Every other day takes its share of the long run, so dropping the cap alone would have lengthened the easy days too, all at once.

## Decision

**1. The half-the-week cap on the long run is gone.** It may now reach the race's target (12 km for a 5K or 10K, 21.1 km for a half, 30 km for a marathon) or half the week, whichever is longer, under the race-distance band and 150 minutes. The 110% single-run cap stages it there, at most 10% over the longest run of the last 30 days. One run may be more than half the week (owner choice).

**2. In a race block, the other days keep the size they had.** They take their share of a long run still held to half the week: half the anchor week, or half of what the volume floor asks for when that is bigger. [TrainingBaseline::forSeason()](app/Services/Run/Plan/TrainingBaseline.php) sizes the two long runs apart, and [LongRunCap](app/Services/Run/Plan/LongRunCap.php) carries both. So the race target never lengthens an Easy, Tempo or Interval day, and none gets shorter. The long run is the longer of that one and what the race target asks for, so it never passes the target to fill a week.

**3. A season with no race has one long run.** It comes from the athlete's own volume, so it sizes the whole week, without the half-the-week cap.

**4. The season's long-run goal asks for what the runner can build to** ([LongRunBuildUp](app/Services/Run/Plan/LongRunBuildUp.php)): every week run as written, each at most 110% of the longest before it. Aiming at the full target would set a goal the plan never reaches.

**5. The level a day is graded against includes the race's pull** ([PlanRenderer::unflooredKmByDate()](app/Services/Run/Plan/PlanRenderer.php)). A runner who follows a long run past their level is following the plan, so it never grows the anchor by itself ([[the-anchor-grows-after-three-steady-weeks]]).

## Why

- *Measured:* injury risk rose when one run passed the longest of the last 30 days by more than 10%. Week-to-week increases showed no such link ([[coaching-evidence#Frandsen2025]]).
- *Measured, in half-marathon and marathon runners:* neither the longest run nor the weekly volume was associated with injury ([[coaching-evidence#Fokkema2020]]).
- No study tests the long run's share of the week, so no share guard replaces the cap.

**Limit of the evidence:** Frandsen compares single runs and says it does not cover progression across several sessions. Building by 10% week after week is untested, so the recovery week every fourth week stays.

## Rejected

- **Capping at half the week actually planned:** holds the long run back longer, for a share no study supports.
- **One cap for the whole week:** the race target would lengthen every easy day at once.
- **Sizing the other days from a separate estimate of the athlete's level:** shortened some days, and let a marathon target lengthen others by more than 10%.
- **Letting the long run carry the rest of the volume floor:** took a 10K runner on two runs a week to 20 km.

## Consequences

Simulated over a 12-week 10K block, every week run as written:

| Runner | Long run before | Long run after | Other days |
|---|---|---|---|
| 8 km a week, 3 runs, longest recent run 5.6 km | 4.6–5.0 km | 6.2 km, building to 12 km in Peak | easy runs unchanged |
| 26 km a week, 4 runs, longest recent run 10 km | 10.4–12 km | the same | the same |

Compared with the previous sizing over 1,680 race blocks (5K to 80 km, 8 to 60 km a week, two to five runs), no Easy, Tempo or Interval day changed, no long run got shorter, and none that grew passed its race target.

- While the 110% cap binds, a recovery week's long run can stay as long as the weeks around it. #2690 covers that.
- A runner with very short recent runs close to the race still can't reach its distance. `LongRunBuildUp` gives the distance they can reach, for the message that will say so.
- Counting the race's pull as level slows the anchor's growth for a runner the thirty-minute floors lift, so their later quality days can end up to 0.4 km shorter than before.
- A low-volume marathon plan may now ask for a long run well past half the week.
- A long run that grows every week is always a new longest distance, so those weeks carry no fast finish ([[a-fast-finish-long-run-for-5k-to-half-goals]]).
