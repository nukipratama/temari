---
title: Race day runs the goal time
description: On race day the block, its per-km pacing splits and the watch steps all run the athlete's stated goal time, whatever the ambition band; training sessions keep prescribing the supported effort.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-07
code_refs:
  - app/Services/Run/Plan/PlanPageAssembler.php
  - app/Services/Run/Plan/CurrentWeekPlanBuilder.php
  - app/Services/Run/Plan/PlanRenderer.php
---

# Race day runs the goal time

**Status:** Accepted (2026-12-07). Owner decision. Supersedes the race-day clause of [[race-ambition-is-shown-and-capacity-is-prescribed]] and the race-day consequence of [[one-race-model-drives-the-plan]].

## Context

Race day was prescribed at `RaceAmbition::prescribedTimeSec()`: the goal, except an unsupported goal ran at the supported time and a low-evidence goal at the slower of the two. The race-day pacing strategy ([[race-pacing-ramps-within-three-percent-of-even]]) spreads a target time over the km, and the issue settling it names the race goal as that target. Spreading the goal while the race-day block ran the prescribed time would show two paces for one race.

## Decision

On race day `PlanPageAssembler` and `CurrentWeekPlanBuilder` pass the race's `goal_time_sec` to `PlanRenderer::dayPayload()`, so the block's pace, the day's per-km `pacing` splits and the intervals.icu steps all add up to the goal, in every ambition band. Training keeps the capacity rule: marathon-class race context, the adapter, goal-pace work and the stepping stone still read the ambition, and the plan's weekly hard-minute budget still sizes race day at the prescribed time.

## Rationale

- **Race day is the attempt at the goal.** The athlete chose the time; the plan's job in the weeks before is to prescribe what fitness supports, which it still does. On the day itself, a pace the athlete did not choose would be overridden in the first km. **Product choice.**
- **One number on race day.** The block, its splits and the watch agree, and race day is graded against the goal it showed.

## Consequences

An unsupported or low-evidence goal now runs its goal pace on race day. The Race page still sets the target beside the supported time ([[the-race-page-sets-the-target-beside-supported-time]]), so the gap stays visible before the race.
