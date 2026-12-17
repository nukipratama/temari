---
title: Only the long run reaches for the race distance
description: The half-the-week cap on the long run is dropped. The 110% single-run cap stages it toward the race distance, while the other days of a race block are sized from the long run the athlete's own level asks for.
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

# Only the long run reaches for the race distance

**Status:** Accepted (2026-12-17). Decision #2682, built in #2689. Partly supersedes the half-the-week cap in [[plan-volume-anchors-on-weekly-mean]], [[a-race-block-never-prescribes-below-habit]], [[recent-single-run-cap-stages-long-run-progression]] and rule 4 of [[an-easy-run-lasts-at-least-thirty-minutes-and-easy-days-share-the-week-evenly]].

## Context

The long run was capped at half the season's anchor week. It was a share rule, not a safety rule. The thirty-minute floors can lift the real week well above a low anchor, so a runner anchored near 8 km a week was held to about 4 km while running 12 km. Every week of the block came out the same, and a 10K plan never got near 10 km.

Every other day takes its share of the long run, so dropping the cap alone would have lengthened the easy days too, all at once.

## Decision

**1. The half-the-week cap on the long run is gone.** The race-distance band and 150 minutes remain its ceiling. The 110% single-run cap stages it there, at most 10% over the longest run of the last 30 days. One run may be more than half the week (owner choice).

**2. In a race block, the other days are sized from the athlete's level, not from the race.** [TrainingBaseline::levelBaselineKm()](app/Services/Run/Plan/TrainingBaseline.php) solves the long run at which the block averages the anchor, or the volume floor when that is bigger. Easy, Tempo and Interval days take their share of that. They still follow the real long run up to half the week, and a recovery or taper week still cuts them, as before, so no day gets shorter than it was ([LongRunCap::shareBasisKm()](app/Services/Run/Plan/LongRunCap.php)).

**3. A season with no race is unchanged in kind.** Its long run already comes from its level, so one baseline sizes the whole week.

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
- **Sizing the other days from the level alone:** shortens them for runners whose long run already fits in half the week.

## Consequences

Simulated over a 12-week 10K block, every week run as written:

| Runner | Long run before | Long run after | Other days |
|---|---|---|---|
| 8 km a week, 3 runs, longest recent run 5.6 km | 4.6–5.0 km | 6.2 km, building to 12 km in Peak | easy runs unchanged |
| 26 km a week, 4 runs, longest recent run 10 km | 10.4–12 km | the same | the same |

- A runner with very short recent runs close to the race still can't reach its distance. `LongRunBuildUp` gives the distance they can reach, for the message that will say so.
- A low-volume marathon plan may now ask for a long run well past half the week.
- A long run that grows every week is always a new longest distance, so those weeks carry no fast finish ([[a-fast-finish-long-run-for-5k-to-half-goals]]).
