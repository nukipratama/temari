---
title: An easy run lasts at least thirty minutes, and easy days share the week evenly
description: Every easy day is at least 30 minutes at the athlete's easy pace in every phase, the long run at least 1.25 times that, and a week's easy days share its easy volume evenly instead of the graded 0.65 / 0.40 split; only the 110% single-run cap and the load guard cut the floor.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-14
code_refs:
  - app/Services/Run/Plan/SegmentGenerator.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Actions/Run/Plan/ResolveRecentEasyPaceAction.php
  - app/Services/Run/Plan/PlanRenderer.php
  - app/Services/Run/Plan/VolumeRedistributor.php
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/ReadinessClamp.php
  - tests/Feature/Plan/EasyRunFloorPlanTest.php
---

> **Partly superseded (2026-12-17) by [[only-the-long-run-reaches-for-the-race-distance]].** In rule 4, half the anchor week no longer bounds the long run itself, only the one a race block's other days are sized from.

# An easy run lasts at least thirty minutes, and easy days share the week evenly

**Status:** Accepted (2026-12-14). Decision #2634, built in #2639. Partly supersedes [[easy-running-absorbs-the-week]] (a trim never takes an easy day below the floor).

## Context

Two athletes were measured on prod (read-only, 2026-12-13 and 14):

- A two-run-a-week athlete coming out of a Sep–Nov lull was anchored at 6.95 km a week. The plan prescribed 1.5–2.3 km easy runs and a 2.3–3.5 km long run. Their usual run is 5–7 km, and every day graded `overreached`.
- A consistent four-run-a-week athlete (25–30 km a week, median run 5.5 km) got a 4.8 km second easy day and 1.9–3.1 km easy days in deload and taper weeks, 12–20 minutes of running.

The cause was the sizing model. [SegmentGenerator::coreKmFor()](app/Services/Run/Plan/SegmentGenerator.php) graded the week's first easy day at 0.65 of the long run and every later one at 0.40, and the phase multiplier then cut both again.

## Decision

**1. An easy day lasts at least 30 minutes at the athlete's easy pace, in every phase.** [TrainingBaseline::forUser()](app/Services/Run/Plan/TrainingBaseline.php) returns `easy_floor_km`: 30 minutes at the VDOT easy pace, the band every guide pace already reads, rounded up to the next tenth. Without a VDOT it uses the median moving pace of the runs of 1 km or more in the last 28 days ([ResolveRecentEasyPaceAction](app/Actions/Run/Plan/ResolveRecentEasyPaceAction.php)). With neither there is no floor. *Convention:* Daniels sets a minimum of about 30 minutes for most easy runs ([[coaching-evidence#Daniels2014]]); no study measures a minimum effective easy duration. Deload and taper keep the floor. *Measured:* a taper cuts volume and keeps frequency, and keeping frequency beat reducing it ([[coaching-evidence#Bosquet2007]]). A 12-minute run keeps the frequency in name only.

**2. The long run is at least 1.25 times the floor**, so it stays the week's longest run. *Heuristic:* 1.25 has no source.

**3. A week's easy days share its easy volume evenly.** For n easy days each gets (0.65 + 0.40 × (n − 1)) / n of the long run ([SegmentGenerator::easyShareOfLong()](app/Services/Run/Plan/SegmentGenerator.php)). The week sums exactly as the graded split did; only the split changes. Every caller passes the week's easy-day count ([PlanRenderer::easyDayCount()](app/Services/Run/Plan/PlanRenderer.php)). *Convention:* low-volume published plans run near-equal easy days with no graded fractions of the long run ([[coaching-evidence#HigdonNovice5K]], [[coaching-evidence#HansonsMarathonMethod]]).

**4. Only the 110% single-run cap and the load guard cut the floor.** The progression cap bounds both floors. *Measured:* injury risk rose when a session exceeded the longest run of the previous 30 days by more than 10% ([[coaching-evidence#Frandsen2025]]). `long_run_cap_km` (the race band, 150 minutes and half the anchor week) still bounds the shares, but it never cuts below the floors: [SegmentGenerator::longRunCeilingKm()](app/Services/Run/Plan/SegmentGenerator.php) raises it to the long floor wherever it is applied again after redistribution. The race-band (16 km or more) and 150-minute caps cannot bind on a 30- or 37.5-minute run, so in practice this lifts the half-the-anchor cap. That cap is a share rule, not a safety rule, and it would hold a low-anchor athlete under the floor indefinitely.

**5. The week may grow past its anchor.** The volume solves ([[a-goal-less-cycle-solves-under-the-session-caps]], [[the-volume-floor-solves-the-weeks-the-plan-lays-out]]) leave the floor out, so a floored week renders above the anchor or volume floor it was solved to.

**6. The current-week trim never goes below the floor.** [VolumeRedistributor::redistribute()](app/Services/Run/Plan/VolumeRedistributor.php) keeps each easy day at the floor or above, and leaves untouched a day already at or under it.

**7. What stays unfloored.** A readiness EasyOnly downgrade of today's session ([ReadinessClamp](app/Services/Run/Plan/ReadinessClamp.php)) keeps its own size: readiness and the load guard outrank the floor. The resume ceiling after a race revision ([Periodizer::boundResumedWeek()](app/Services/Run/Plan/Periodizer.php)) does not outrank it: its multiplier search treats floored days as fixed, and the floor lifts its days above the ceiling.

## Consequences

The two measured athletes, reproduced in [EasyRunFloorPlanTest](tests/Feature/Plan/EasyRunFloorPlanTest.php):

| Athlete | Week | Before | After |
|---|---|---|---|
| Two runs, 6.95 km anchor, 7:50/km | build | easy 2.3, long 3.5 (5.8 km) | easy 3.9, long 4.9 (8.8 km) |
| Two runs, 6.95 km anchor, 7:50/km | deload | easy 1.5, long 2.3 (3.8 km) | easy 3.9, long 4.9 (8.8 km) |
| Four runs, 24.4 km anchor, 6:00/km | peak | easy 8.1 and 5.0 beside tempo 8.1, long 11 | easy 6.6 and 6.6 beside tempo 8.1, long 11 |
| Four runs, 24.4 km anchor, 6:00/km | taper | easy 4.9 and 3.0, then easy 3.2 in race week | easy 5.0 and 5.0, then easy 5.0 |

- Deload and taper weeks shrink less: the four-run athlete's deload weeks rise from 17.2 and 19.8 km to 22.0 and 23.1 km. The deload and taper multipliers are unchanged.
- A trial, a race or a quality day is never lifted to the floor.
- An athlete whose recent runs are all shorter than about 30 minutes can meet the 110% cap before the floor, and the cap wins.
- Session sizes are computed at render time, so the floor and the split show on the next page load. A regeneration refreshes the stored intensity prescriptions that were fitted to the old sizes.
