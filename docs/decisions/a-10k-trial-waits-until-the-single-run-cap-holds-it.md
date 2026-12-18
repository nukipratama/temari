---
title: A 10K trial waits until the single-run cap holds it
description: A half marathon or longer goal runs a 5K time trial until 110% of the longest run of the past 30 days reaches 10 km, then a 10K; the aim and the recent-evidence skip follow the distance the trial runs.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-18
code_refs:
  - app/Services/Run/Plan/TimeTrial.php
  - app/Services/Run/Plan/TimeTrialSchedule.php
  - app/Services/Run/Plan/PlanInputs.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - tests/Unit/Services/Run/Plan/PlanForecastTest.php
---

# A 10K trial waits until the single-run cap holds it

**Status:** Accepted (2026-12-18). Decision #2708. Partly supersedes rule 1 of [[a-time-trial-every-six-weeks]].

## Context

A half marathon or longer goal always ran a 10K trial, and a trial is sized from its distance alone, never under the 110% single-run cap ([[recent-single-run-cap-stages-long-run-progression]]). For a runner whose longest recent run is about 4 km, the trial was by far the longest run of their block. It then became the longest run the cap reads, so the next long run could be 110% of 10 km.

A simulation of 600 synthetic race blocks, run through [PlanForecast](app/Services/Run/Plan/PlanForecast.php) as a runner who follows the plan, put the 10K trial over the cap in every 15K, half and marathon block at 8 and 10 km a week (up to 2.9×), 87 of 90 at 12 km and 48 of 90 at 15 km. A runner on 10 km a week went 4.4 km, a 10K trial, then 11, 12.1 and 13.3 km long runs.

## Decision

1. **Distance.** A half marathon or longer goal runs a 10K trial only when the 110% single-run cap of the week being planned (`long_run_progression_cap_km`) is at least 10 km; until then it runs a 5K ([TimeTrial::distanceFor()](app/Services/Run/Plan/TimeTrial.php), read through `PlanInputs::timeTrialDistanceM()`). Shorter goals, a season with no race, no supported time and no quality slot keep the 5K, as before.
2. **Aim and evidence follow the distance.** [PlanInputsGatherer](app/Services/Run/Plan/PlanInputsGatherer.php) reads the supported time and recent evidence at both distances (`timeTrialReadings`) and hands the trial the pair for its distance, so recent evidence at one distance never skips a trial at the other. A trial already placed in a cycle still holds that cycle, whatever its distance. Each forecast week picks its own pair from its own cap (`PlanInputsGatherer::atWeek()`).
3. **The trial is still exempt.** A 5K trial is never shortened by the cap. It can pass the cap for a runner whose longest run is under about 4.5 km, by at most 1.43× in the simulation.

## Why

- *Measured:* against the longest run of the past 30 days, a run more than double it had the highest injury hazard of any spike (HR 2.28, 95% CI 1.50–3.48), and runs >10–30% and >30–100% longer were also raised ([[coaching-evidence#Frandsen2025]]). The study measured distance only and did not exempt hard sessions.
- *Coaching practice:* a novice half plan runs a 5K race after a 6-mile long run and saves its 10K race for after an 8-mile long run ([[coaching-evidence#HigdonNoviceHalf]]).
- *Measured:* Riegel from shorter races was calibrated to the half marathon, so a 5K trial costs a half aim little ([[coaching-evidence#VickersVertosick2016]]).
- *Heuristic:* the cap the trial waits for is the same 110% that sizes every other session, so no new number is added.

## Rejected

- **Keeping every half-or-longer trial at 10K:** a jump of more than double the longest recent run, and the long runs after it ride on it.
- **Delaying the trial until a 10K fits:** the simulation left 39 to 59 of 90 low-volume blocks with no trial at all.

## Consequences

- The long run no longer climbs off the trial, so a low-volume runner reaches race day with a shorter longest run: a median of 9.8 km instead of 15 km at 8 km a week. The Race page says so when it falls short ([[a-goal-out-of-reach-is-said-with-a-way-forward]]).
- A trial written for a week ahead may change distance when that week is planned again, as the cap moves with the runs behind it.
- A half runner's 5K trial gives 5K evidence, which the supported half time already reads.

## See also

- [[a-time-trial-every-six-weeks]] — the trial's schedule, gate and grading, unchanged
- [[recent-single-run-cap-stages-long-run-progression]] — the 110% cap the trial waits for
- [[the-weeks-ahead-are-a-forecast-of-following-the-plan]] — how a forecast week plans its own trial
