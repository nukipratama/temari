---
title: A quality day is long enough for its session
description: A Tempo or Interval day is extended until its warmup, hard work and recoveries fit, under the 110% single-run cap. A session that can't fit shortens to ten hard minutes or two reps before the day turns Easy.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-17
code_refs:
  - app/Services/Run/Plan/SegmentGenerator.php
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/IntensityPrescriptionResolver.php
  - app/Services/Run/Plan/ReadinessClamp.php
  - app/Services/Run/Plan/PlanRenderer.php
  - tests/Feature/Plan/RecoveryWeekAndQualityDayPlanTest.php
---

> **Partly superseded (2026-12-18) by [[the-peak-week-goal-is-sized-by-the-forecast]].** The peak-week goal's target now counts a lengthened quality day, through the forecast.

> **Partly superseded (2026-12-17) by [[the-weeks-ahead-are-a-forecast-of-following-the-plan]].** Plan's future weeks now count a lengthened quality day. The season goals' targets still don't.

# A quality day is long enough for its session

**Status:** Accepted (2026-12-17). Decision #2684, built in #2053. Partly supersedes point 1 of [[trial-weeks-and-eased-taper-days-sit-outside-the-floor]].

## Context

A Tempo or Interval day was a share of the long run and nothing else. At low volume that share is too short for a warmup and a full set, so the day turned Easy. A runner on about 8 km a week lost every build session this way, and their only hard work was the time trial.

## Decision

**1. The day is at least as long as its session** ([SegmentGenerator::sessionKm()](app/Services/Run/Plan/SegmentGenerator.php)): warmup, hard work and recoveries. A day already long enough does not change. The length is worked out from the stored prescription each time the day is sized, so the plan, the grade and the narrators agree.

**2. The 110% single-run cap wins.** When the full session can't fit under it, the session shortens by the minute, or by the rep, down to ten hard minutes or two reps. Only when that doesn't fit either does the day turn Easy and say why.

**3. The hard-minute budget and two hard days a week still win.** The budget is worked out on the lengthened day. A Tempo it trims now also shortens by the minute, where it used to drop a whole block at a time.

**4. The readiness clamp still wins.** At `ModerateOk` the day keeps its distance and 75% of its hard minutes.

**5. The lengthening counts as the athlete's level** ([PlanRenderer::unflooredKmByDate()](app/Services/Run/Plan/PlanRenderer.php)), so running it as written never grows the anchor by itself ([[the-anchor-grows-after-three-steady-weeks]]).

**6. With no VDOT,** the session is sized at the athlete's recent easy pace, the one behind the thirty-minute floor. With no known easy pace, the day keeps its share of the long run.

A time trial is unchanged.

## Why

- *Measured:* a single run more than 10% over the longest recent one carried risk, and the week-to-week ratio did not ([[coaching-evidence#Frandsen2025]]). So the day may grow up to that cap.
- *Measured, in other groups or formats:* small doses of hard running help. One 4-minute bout three times a week raised VO2max in inactive, overweight men ([[coaching-evidence#Tjonna2013]]), and 10-20-30 sessions improved runners' 5 km times ([[coaching-evidence#GunnarssonBangsbo2012]], [[coaching-evidence#Gliemann2015]]).
- *Heuristic:* the ten-minute minimum. No study tests a minimum dose in trained runners.

## Rejected

- **Shrinking the session before extending the day,** **pickups under ten minutes,** and **keeping the day Easy:** settled in #2684.
- **Storing the session's length on the row:** it would go stale when the athlete's easy pace changes, and the day would render Easy again.

## Consequences

- The volume-floor solve and the season summary size a quality day by its share, so a week with a lengthened day runs over the figure they show.
- The resume ceiling after a race revision is worked out before sessions are chosen, so a lengthened day can put that week slightly over it.
- A low-volume runner's anchor grows more slowly than it did when those days ran Easy at the thirty-minute floor.

## See also

- [[a-recovery-week-takes-its-cut-from-the-long-run]]
- [[plan-periodizer]]
