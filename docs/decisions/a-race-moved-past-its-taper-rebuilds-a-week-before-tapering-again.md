---
title: A race moved past its taper rebuilds a week before tapering again
description: When a race moves later after its taper has run, the plan never tapers longer than three weeks in one stretch; the current week rebuilds at the build level and only the weeks after it taper, and the resume ceiling reads the weeks before the taper.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-07
code_refs:
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Plan/PlanInputs.php
---

> **Partly superseded, 2026-12-23, by [[a-new-date-within-a-week-reopens-a-closed-race]]:** a race postponed the day after race day keeps its season instead of starting a new one.

# A race moved past its taper rebuilds a week before tapering again

**Status:** Accepted (2026-12-07). Partly supersedes [[a-race-block-tapers-two-weeks-and-recovers-in-peak]] (rule 1, for a race moved after its taper) and [[a-race-event-keeps-its-season]] (the window the resume ceiling reads).

## Context

An athlete ran a two-week taper into a 10K time trial, stopped at 5 km on race day, and postponed the race two weeks (#2581). The season is kept, so [PhaseSchedule::forRace()](app/Services/Run/Plan/PhaseSchedule.php) recounts the arc toward the new date, and its last two weeks, the next two weeks, are Taper again. The athlete faced four reduced weeks in a row.

A reproducing test in [RacePostponementPlanTest](tests/Feature/Plan/RacePostponementPlanTest.php) measured two causes:

- **The arc re-tapers.** Two weeks of 40 km, then 24 km and 15 km of taper. A postponement on race day to two weeks later planned the next week as a 29.1 km taper week. The resume ceiling of [[a-race-event-keeps-its-season]] was 1.1 × 29.75 = 32.7 km and did not bind. The arc alone stacked the second taper.
- **The resume ceiling reads the taper.** A postponement of three weeks already gives a Peak week first, but the ceiling held it at exactly 32.7 km, because three of the four trailing weeks were Peak (40 km) and taper (24 km and 15 km). The taper's deliberate cut was read as the athlete's capacity.

No study tests a taper, a postponement and a second taper. Pyne, Mujika and Reilly name repeated peaking as a gap in taper research ([[coaching-evidence#PyneMujikaReilly2009]]). The rule below is a heuristic built on what the taper literature does show.

## Decision

**1. A taper never runs longer than three weeks in one stretch.** [Periodizer](app/Services/Run/Plan/Periodizer.php) `LONGEST_TAPER_WEEKS` is 3. In Wang 2023, every taper of 21 days or less improved time-trial performance significantly. The one data set past 21 days had the smallest effect, which was not significant ([[coaching-evidence#Wang2023]]). Bosquet 2007 puts the optimum at about two weeks ([[coaching-evidence#Bosquet2007]]). A longer reduction risks the loss of adaptation that an insufficient stimulus brings within weeks ([[coaching-evidence#MujikaPadilla2000a]]).

**2. When the arc would break that, the current week rebuilds.** [PlanInputsGatherer](app/Services/Run/Plan/PlanInputsGatherer.php) `taperWeeksRun()` counts the weeks straight before the current one whose first planned day was Taper (`PlanInputs::$taperWeeksRun`). The count runs only when a race is set. In `Periodizer::sliceFromCurrentWeek()`, the current week becomes Peak when all three of these hold:
- the arc makes the current week Taper;
- it is not race week;
- the weeks already tapered plus the arc's weeks left exceed three.

Peak runs at the build level, the pre-taper level. The weeks after it keep the arc's taper, so a two-week postponement runs rebuild, then race week at 0.4× of the build level.

One week, not more: the issue asks for a short rebuild. A modelling study also found that raising load late in a taper kept fatigue removal intact. Its gain was very small: 0.01% in athletes and 0.04% in non-athletes ([[coaching-evidence#ThomasMujikaBusso2009]]). A reactive deload or a post-race recovery week still overrides the rebuild, since both apply after it.

**3. The resume ceiling reads the weeks before the taper.** `PlanInputsGatherer::resumeTrailingMeanKm()` drops the weekly snapshots of the weeks already tapered before it takes the four-week mean. Everything else in [[a-race-event-keeps-its-season]] stands: the 1.1× ceiling, the minimum of two weeks of history and the revision window.

## Consequences

- The race above, postponed on race day by two weeks, runs a 44 km rebuild week, the 40 km pre-taper mean × 1.1, which is under the arc's Peak level. Race week follows at 21 km. Postponed by three weeks, it runs the same rebuild and then the arc's two-week taper.
- A race moved by one week, from race day or from inside the taper, keeps the arc's taper: two weeks already tapered plus race week, or one plus two, is three.
- An unmoved race never meets the rule, because its taper weeks run plus its weeks left always equal the taper length.
- The arc that [SeasonSummaryBuilder](app/Services/Run/Plan/SeasonSummaryBuilder.php) draws is unchanged. The rebuild is a current-week override, like a reactive deload, and the stored rows carry it.
- A postponement made the day after race day, once the season has ended, starts a new season. The rule turns its first week into the same rebuild, because the taper weeks are read from the stored plan rows, not from the season.
