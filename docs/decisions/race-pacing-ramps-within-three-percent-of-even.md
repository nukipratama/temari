---
title: Race pacing ramps within three percent of even
description: A race or time-trial pacing strategy is one slider from a 3% negative split to a 3% positive split in 0.5% steps, starting at a 0.5% negative split; pace ramps linearly across the km, the splits sum to the target, and each km's watch window is 2% either side of its target.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-06
code_refs:
  - app/Services/Run/Plan/PacingStrategy.php
  - app/Services/Run/Plan/PlannedSplit.php
  - app/Services/Run/Plan/PaceRange.php
---

# Race pacing ramps within three percent of even

**Status:** Accepted (2026-12-06). The owner chose the cap, the step, the default, the ramp and the window from the evidence below.

## Context

Race and time-trial days run as one block at the goal pace, so the watch carries one pace for the whole distance. Issue #2584 adds a pacing strategy, as Garmin PacePro and COROS Pace Strategy offer: one slider from "start slower" through "even" to "start faster" that spreads the target time over the km. Races carry no course or elevation, so the slider has no hill axis and every course is treated as flat. A review of the COROS slider faulted it for allowing spreads no runner would plan on a flat course, so this note caps the range from the pacing literature and sets the default, the ramp shape and each km's watch window.

## Decision

`PacingStrategy::splits()` takes the distance, the target time and a slider position and returns one `PlannedSplit` per km, plus a partial last km when the distance leaves 50 m or more (97 m on a half marathon). A shorter remainder joins the last km (10,001 m ends on a 1,001 m km), since a few metres are too brief to pace on a watch and would plan a 0 s split; the owner chose the 50 m cut-off.

- **Spread.** A position's spread is the second half's time minus the first half's, as a share of an even half. Below zero is a negative split (start slower), above zero a positive split (start faster).
- **Range and step.** ±3% in `PacingStrategy::STEP_PERCENT` (0.5%) steps, so `MAX_POSITION` is 6 and the slider has 13 positions.
- **Default.** A 0.5% negative split (`PacingStrategy::DEFAULT_POSITION` −1), where every new race and every time trial starts. Each has its own slider; there is no account-wide setting.
- **Ramp.** Pace changes linearly with distance, from `1 − s` to `1 + s` times the even pace for a spread `s`. Cumulative time is rounded to whole seconds at each km, so the splits sum exactly to the target, and the full km are ordered along the ramp so that a one-second rounding never steps against it. A last km of any other length takes its pace from the unrounded ramp, since rounding a 50–99 m partial by up to half a second moves its pace by up to 10 s/km, 4% of a 4:10/km pace and beyond its ±2% window at any pace quicker than 8:20/km.
- **Window.** Each km's watch window is its own target pace ±`PacingStrategy::WINDOW_PERCENT` (2%), from `PlannedSplit::paceRange()`.

A 61:00 10K at −3% runs 6:16, 6:14, 6:11, 6:09, 6:07, 6:05, 6:03, 6:01, 5:58, 5:56, halves of 30:57 and 30:03. At 6:06/km the window is 5:59 to 6:13.

## Rationale

- **Even is the centre.** For events longer than about two minutes an even distribution of pace tends to give the best time ([[coaching-evidence#AbbissLaursen2008]]), and time lost early cannot be won back once pace has dropped below the fatigue threshold ([[coaching-evidence#FukubaWhipp1999]]). In 78,912 Boston finishers even pacing had the fastest finishes in every age and performance stratum ([[coaching-evidence#Dong2026]]). Modern marathon world records are near-even with a slight second-half speed-up, with a pace variation of 1.5–1.7% ([[coaching-evidence#Diaz2019]]). **Measured** (observational).
- **±3% covers the plans good runners run and stops where fading begins.** Over 191,693 10K performances, the fastest sixth slowed 0.6–1.6% from the first 3 miles to the last 3.2, and the slowest sixth 3.4–3.8% ([[coaching-evidence#Deaner2016]]). Elite marathon records varied 1.5–1.7% ([[coaching-evidence#Diaz2019]]). A spread past 3% plans the profile of the runners who faded. **Measured** basis; the 3% cut-off is **heuristic**.
- **The start-faster side stays symmetric.** A 3% or 6% faster first mile did not harm 5K times in a crossover trial of 11 trained women ([[coaching-evidence#Gosztyla2006]]), and 5K and 10K world records open with a fast first km ([[coaching-evidence#Tucker2006]]). Over longer distances a fast start is followed by lost speed ([[coaching-evidence#Renfree2013]], [[coaching-evidence#Smyth2021]]), but 3% stays inside what the 5K trial tolerated. **Measured** (small trial, observational); symmetry is a **product choice**.
- **The default is a 0.5% negative split.** Outcome data favour even pace: the best performers in mass and elite races ran near-even ([[coaching-evidence#Dong2026]], [[coaching-evidence#Renfree2013]]), and no trial has prescribed a slower-than-even start to recreational runners at 5K to marathon; the one prescribed-start trial at a race distance found a faster first mile no worse than even ([[coaching-evidence#Gosztyla2006]]). Reviews advise a realistic, conservative start ([[coaching-evidence#Casado2021]], [[coaching-evidence#Hanley2016]]), and runners who fade are the ones who started faster than they could hold ([[coaching-evidence#Renfree2013]], [[coaching-evidence#Smyth2021]]). One step slower than even plans that conservative start as a buffer against overshooting early, at a cost the outcome data cannot detect: a 61:00 10K runs 6:08 down to 6:04, inside the ±2% window of even pace. **Heuristic**; the owner chose it over even, which the outcome data alone would pick.
- **The ramp is linear.** No study compares a planned linear ramp with a half-way step or another shape. World records are U-shaped, with a fast first and last km ([[coaching-evidence#Tucker2006]]), which a one-axis slider cannot express. Minute-to-minute pace variation up to a 7% coefficient of variation did not change the energy cost of running ([[coaching-evidence#Ranum2021]]), so a gradual ramp of at most ±3% is well within what the body tolerates. **Heuristic**; the owner chose the linear ramp over two halves.
- **The window is ±2%.** GPS watches measured a 0.9–4.1% distance error on an open track and more in built-up areas over segments of 0.4–4.3 km ([[coaching-evidence#GilgenAmmann2020]]). Without feedback, recreational runners missed a prescribed 400 m lap by 9.5 ± 6.6 s and collegiate runners by 2.9 ± 3.2 s ([[coaching-evidence#Green2010]]). ±2% is the narrowest window that does not alert on watch error alone in open areas, and it is tight enough that a first km run 18 s fast, which the 5%-quicker hard-step window in [PaceRange.php](app/Services/Run/Plan/PaceRange.php) allows, alerts. **Measured** basis; the 2% width is **heuristic**, and the owner chose it over 3%.

## Consequences

Layers 2 to 6 of #2584 store each race's and each trial's position, send one intervals.icu step per km with this window, show the splits on the race page and day panels, give them to the narrators, and compare planned with actual splits after the run. A spread wider than 3% cannot be stored. A race's other hard steps keep the 5%-quicker window.
