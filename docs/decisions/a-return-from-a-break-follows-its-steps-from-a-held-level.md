---
title: A return from a break follows its steps from a held level
description: A return from a break climbs only by its Daniels steps and ends after its last one, never by the trailing mean of the plan's own weeks, and its established level counts only a six-week window the athlete ran at for three weeks, so one or two outlier weeks never start one.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-19
code_refs:
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - tests/Unit/Services/Run/Plan/SeasonServiceTest.php
  - tests/Unit/Services/Run/Plan/TrainingBaselineTest.php
  - tests/Feature/Plan/ReturnFromBreakPlanTest.php
---

# A return from a break follows its steps from a held level

**Status:** Accepted (2026-12-19). Issues #2762 and #2765. Partly supersedes [[a-return-from-a-break-ramps-back-to-the-established-level]]: rule 1 (how the established level is read) and rule 6 (what the anchor takes during a return, and when it ends). Its other rules stand. Also partly supersedes [[a-return-from-a-break-brings-the-race-floor-down]]: a race season opened during a return takes the trailing mean as its floor only up to the return's anchor.

## Context

**The level followed the plan's own weeks (#2762).** During a return the anchor was the largest of itself, the trailing mean and the step's share of the established level P. An athlete who follows the plan runs the plan's weeks, and at a low anchor the thirty-minute easy floors, a time trial and the long-run pull lift those weeks well above it. The trailing mean then fed the plan's overshoot back into the anchor every week.

A measured low-volume runner showed it. Their level was 8.23 km, P 19.8 km, after a 15-week break. They had three runs a week and a 10K on 2027-03-06. Following the plan from the Monday their return started, their level went 8.23, 8.23, 10.32, 12.07, 13.35, 15.10 km. No designed step set it: 6.53 and 9.9 km sat below it, and the return ended before its 13.86 km step. The return then ended on 2027-01-18, five weeks into a twelve-week return, because the same trailing mean passed 75% of P. It ended at 15.10 km, not at P.

**Two outlier weeks set a level never held (#2765).** P was the highest six-week trimmed mean in 26 weeks. The trim drops one week at each end, so a window with two outlier weeks keeps one of them. A steady 25 km runner with two 100 km weeks got a P of 43.75 km, read as being on a break and started a return.

## Decision

**1. The established level is a level the athlete held** ([TrainingBaseline::establishedLevelKm()](app/Services/Run/Plan/TrainingBaseline.php)). It is still the highest six-week trimmed mean in the last 26 weeks, but a window counts only when at least three of its six weeks reached 75% of that mean (`AT_LEVEL_SHARE`, `LEVEL_HELD_WEEKS`).

- 75% is the same "at the level" test that arms a return and dates its break. *Heuristic*, as in the earlier decisions.
- Three weeks is the time Daniels holds a load before raising it ([[coaching-evidence#Daniels2022]]). The same convention sets three steady weeks for [[the-anchor-grows-after-three-steady-weeks]].
- One or two outlier weeks fall short, so their window does not count. Three weeks at a higher level do count.
- An athlete with no outliers keeps the level they had. A window whose weeks are all near its trimmed mean passes. The measured runner's P stays 19.8 km.

**2. During a return only its steps raise the anchor** ([SeasonService::rampBackFromBreak()](app/Services/Run/Plan/SeasonService.php)).

- The trailing mean is read once, when the return arms. The anchor then starts at the largest of the season's anchor, the trailing mean and the first step, as before. That trailing mean is the athlete's own running before the return.
- After that, the anchor is the larger of itself and the current step's share of P. The trailing mean no longer counts, because it is mostly the plan's own weeks.
- A collapse still lowers the anchor, which a step then lifts again, as before.

**3. A season opened during a return keeps the return's anchor** ([SeasonService::ensureCurrent()](app/Services/Run/Plan/SeasonService.php)).

- At rollover, or when a race starts or ends, the new season carries the old season's anchor if the athlete followed the plan.
- Otherwise it takes the lower of that anchor and the trailing mean.
- A race season opened this way takes the lower of the trailing mean and that anchor as its volume floor. Before, its floor was the trailing mean alone, which sat above the step and set the level through `Season::levelKm()`.
- So a season change never brings back the trailing mean that rule 2 leaves out. The measured runner's return outlasts their race season, so their next season opens during it.

**4. A return ends after its last step, at P.** The early end, "once the trailing mean is back to 75% of P on its own", is gone. A missed week still holds a step, so a return lasts at least its designed length and longer when weeks are missed.

## Why

- **Daniels' return is set by time.** Each step lasts a set number of weeks, by the length of the break ([[coaching-evidence#Daniels2014]], [[coaching-evidence#Daniels2022]]). Running more in a week does not shorten a step.
- **Running the plan's weeks does not show a higher capacity.** An injury comes from load that exceeds what a structure can take ([[coaching-evidence#Bertelsen2017]]). A return rebuilds that capacity after detraining ([[coaching-evidence#MujikaPadilla2000b]]). The floors set the size of the plan's weeks at a low anchor. Running those weeks is following the plan, not a sign that the athlete is back at P. [[the-anchor-grows-after-three-steady-weeks]] reads growth against the plan's weeks before the floors for the same reason.
- **A level is the load an athlete is used to.** Training-load research treats what an athlete is adapted to as their chronic load, averaged over weeks, and a short spike as acute load ([[coaching-evidence#Gabbett2016]]). One or two weeks well above the rest are a spike, not a level.

## Rejected

- **Ending the return when the athlete outruns the plan to 75% of P.** At a low anchor the floors already ask for nearly 75% of P (about 15 km a week against a 14.85 km trigger for the measured runner). Following the plan would look like outrunning it. Daniels' schedule is set by time anyway.
- **The median of six weeks instead of the trimmed mean.** It ignores two outliers too, but it lowers every athlete's level (the measured runner's from 19.8 to 19.35 km), not only the ones with spikes.
- **Trimming two weeks from the top.** This lowers every level too, and three outlier weeks would still count.
- **Capping the level against the median.** It needs a new ratio with no source.

## Consequences

- The measured runner's level, through race week: 8.23 km for three weeks, then 9.9, 13.86 and 16.83 km, three weeks each. The return is still on its last step in race week ([ReturnFromBreakPlanTest](tests/Feature/Plan/ReturnFromBreakPlanTest.php)). The plan's weeks change less than the level, because the floors set the early weeks' size. They ask a little more late in the block than before, since the return reaches its 85% step instead of stopping at 15.10 km.
- A return under way when this deploys keeps its frozen state. From the next regeneration it climbs by its steps only.
- An athlete who runs well past the steps on their own waits out the return before [[the-anchor-grows-after-three-steady-weeks]] can raise the anchor, at most twelve weeks plus any missed ones.
- The week-to-week ceiling in place is the growth limit of [[the-anchor-grows-after-three-steady-weeks]], which waits during a return. A step lifts the level by up to 52% (33% to 50% of P), and the measured runner's by up to 40% (9.9 to 13.86 km). The measured runner's week rises 12% across that step (18.1 to 20.3 km), or 37% from the recovery week between them. Before this change the same recovery week was followed by a 40% rise.
