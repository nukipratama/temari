---
title: A return steps up without a weekly cap
description: A return from a break climbs and ends in Daniels' steps as designed, with no week-to-week limit on the week a step or the return's end produces; the 110% single-run cap bounds every run in it.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-19
code_refs:
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - tests/Feature/Plan/ReturnFromBreakPlanTest.php
---

# A return steps up without a weekly cap

**Status:** Accepted (2026-12-19). Issue #2772. Adds to [[a-return-from-a-break-follows-its-steps-from-a-held-level]] and supersedes nothing.

## Context

A return from a break moves the anchor in Daniels' steps and ends at the established level P. Only the 110% single-run cap limits the week a step produces. The 20% growth limit of [[the-anchor-grows-after-three-steady-weeks]] waits during a return.

A goal-less prod athlete showed the size of it. They are on an 8-week break from a P of 24.25 km, stepping at 33%, 50% and 75% of P, three weeks each. In [ReturnFromBreakPlanTest](tests/Feature/Plan/ReturnFromBreakPlanTest.php), a fixture with their weekly history, which dates the break at 7 weeks and takes the same steps, follows the plan, and the week the return ends asks 26.4 km after 19.2 km, 37% more. Daniels' steps themselves lift the level by 52% (33% to 50% of P), 50% (50% to 75%) and 33% (75% to 100%).

## Decision

**The steps stand as designed.** No week-to-week limit applies to the week a step or the return's end produces. [SeasonService::rampBackFromBreak()](app/Services/Run/Plan/SeasonService.php) moves the anchor to the step's share of P, and to P at the end, in one week.

**The 110% single-run cap bounds every run in those weeks**, as it bounds every session ([TrainingBaseline::progressionCapKm()](app/Services/Run/Plan/TrainingBaseline.php)). In the fixture's end week, two of its three runs sit at their cap and none goes over it.

## Why

- **The week-to-week ratio has no clear injury link.** In 5,200 runners, a single session over the longest recent run carried risk and the week-to-week ratio did not ([[coaching-evidence#Frandsen2025]]). A graded weekly progression did not cut injuries in novices ([[coaching-evidence#Buist2008]]). The signal for 20–60% weekly increases showed only at day 21 ([[coaching-evidence#Damsted2019]]), and past 30% over two weeks it was not significant ([[coaching-evidence#Nielsen2014]]).
- **The cap the evidence supports is already there.** The 110% single-run cap is the session-level guard [[coaching-evidence#Frandsen2025]] points to, and it binds in the end week.
- **A weekly cap would replace Daniels' table, not trim it.** A 20% limit binds at nearly every step, which would turn the return into a plain 20% ramp ([[coaching-evidence#Daniels2014]], [[coaching-evidence#Daniels2022]]).
- **A return rebuilds to a level the athlete held.** Growth into volume they never ran takes the cautious 20% side ([[the-anchor-grows-after-three-steady-weeks]]). A return goes back to a held level on a schedule made for that.

## Rejected

- **The 20% growth limit at a return's steps and end:** see above. It would also need the level search to run on every page load during a return, since steps move there and growth moves only on a regeneration.
- **Ending the return over two weeks:** no source gives a split, and the single-run cap already spreads the rise across the runs of the week.

## Consequences

- The fixture's end week rises 37%, and its level holds at P after that.
- If a separate week-to-week ceiling is added, it has to state whether it applies inside a return. This decision says it doesn't need to apply there.
