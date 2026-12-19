---
title: A race block never prescribes below habit, and the load guard outranks that
description: A race block averages at least the athlete's recent actual weekly mean, climbs to its readiness long run and holds it until the taper, keeps its last recovery week off the last Build week, derives its long-run goal from the plan, gives way to a load deload that it records, and holds every increase above habit until the load guard's recent runs are scored.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-09-18
code_refs:
  - app/Services/Run/Plan/PhaseSchedule.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/PlanPageAssembler.php
  - app/Models/Season.php
  - app/Models/PlanAdaptation.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Ingest/HydrationBacklog.php
---

> **Partly superseded (2026-10-02) by [[a-load-label-supports-a-concern-it-never-decides-one]].** Rule 5's "an overreaching form … still deloads the current week" no longer holds: a load label never forces a deload. Monotony, strain and a missed week still do. The rest of this decision stands.

> **Partly superseded (2026-10-02) by [[monotony-and-strain-describe-a-week-they-never-deload-it]].** Monotony and strain no longer deload a week either; reported concerning pain or illness, and a missed week, still do.

> **Partly superseded (2026-10-08) by [[a-race-block-tapers-two-weeks-and-recovers-in-peak]].** Rule 2's move now applies to the last week before Taper, since the recovery-week cadence runs through Peak: a recovery week may precede Peak and never precedes Taper. The rest of this decision stands.

> **Partly superseded (2026-10-09) by [[a-race-floor-solves-under-the-session-caps]].** Rule 1's floor is no longer one division: it is bisected under `long_run_cap_km` and the progression cap, and an unreachable floor takes the best reachable figure.

> **Partly superseded (2026-10-09) by [[the-volume-floor-solves-the-weeks-the-plan-lays-out]].** Rule 6's "each one matches the athlete's mean" and the clarification's "no training week exceeds habit" no longer hold: a held block's training weeks average the floor, each within 10% of it.

> **Partly superseded (2026-12-17) by [[only-the-long-run-reaches-for-the-race-distance]].** Half the week no longer bounds the readiness long run. The 110% cap stages it instead.

# A race block never prescribes below habit, and the load guard outranks that

**Status:** Accepted (2026-09-18)

## Context

The #1000 audit simulated a real athlete's 12-week 10K block and found four problems, all pointing the same way (#1013):

- **The block prescribed less than the athlete already ran.** It averaged 22.05 km/week, against a 25.91 km actual twelve-week mean. The six-week trimmed anchor was 24.4 km, and two recovery weeks, a Peak held at 0.92 of Build and a single taper dragged the mean below even that.
- **The second recovery week landed on the last Build week.** [PhaseSchedule](app/Services/Run/Plan/PhaseSchedule.php) put one on every fourth ramp week, and index 7 of that block was the ramp's last. The block went deload, then Peak.
- **The long run peaked at 10.1 km five weeks out,** then dropped to 9.2 km for the three Peak weeks.
- **The season goal asked for a 12 km long run that the plan never prescribed.** The goal read a fixed readiness table ([[the-block-opens-on-a-computed-date]]), and the plan read the volume share.

Each of these has a defensible cautious reading for an athlete whose biggest week the app flagged `overreaching`. The owner decided them together, including how they interact.

## Decision

> **Extended (2026-12-19) by [[a-return-from-a-break-brings-the-race-floor-down]].** During a return from a break the floor is the trailing mean of the running since the break, not the twelve-week mean.

**1. Volume floor.** A race season freezes the athlete's plain twelve-week actual mean at creation as `seasons.volume_floor_km`. [TrainingBaseline::volumeFloorKm()](app/Services/Run/Plan/TrainingBaseline.php) solves for the long-run baseline at which the block's weeks, laid out by `WeekPlanBuilder` and sized by `SegmentGenerator::coreKmFor()`, average that floor. Every session scales linearly off the baseline except race day, so one division solves it. It is a floor on the block's mean, not on every week: recovery and taper weeks sit under it, and Build and Peak carry the difference. A season opened before this decision is backfilled from the weeks before its start. After a collapse, the floor comes down with the anchor, because the weeks it averaged no longer describe the athlete. The half-the-week long-run cap is sized off the bigger of the anchor and the floor, because the floor is the week the plan now prescribes. The race-distance band and the 150-minute time cap still bind. A goal-less season has no floor.

**2. The last recovery week moves off the last Build week.** A scheduled recovery week that would land on the ramp's last week moves one week earlier, so a Build week always sits between it and Peak. The ramp still counts Build weeks. In a twelve-week 10K block that is still three of them, so the realised ceiling stays at 1.1556. The volume comes from the floor, not from this move.

**3. The long run climbs or holds until the taper.** Peak holds the Build ramp's level instead of dropping to 0.92 of it, and the taper cuts from that level. A recovery week, scheduled or reactive, still dips, as it always has.

**4. The long-run goal is the plan's, and the plan reaches the readiness distance.** The readiness table (10K 12 km, half 18 km, marathon 30 km) moved from the goal generator into `TrainingBaseline` as a long-run floor. Bounded by the athlete's own cap, it is divided by the block's biggest Build or Peak multiplier, the same way the race-distance floor is, so the athlete gets there by running the ramp. It now applies to a marathon too, where the cap is what binds. [SeasonService::generateGoals()](app/Services/Run/Plan/SeasonService.php) sets `season_longest_long_run_km` to the longest long run the season's own arc prescribes, for race and goal-less seasons alike. A goal the plan never schedules a session for can no longer be generated.

**5. The load guard outranks all four.** Nothing above touches [PlanAdapter](app/Services/Run/Plan/PlanAdapter.php): an overreaching form, excess monotony or strain, or a missed week still deloads the current week, and the floor is a target the guard is allowed to break. When a deload turns a week of a floored season down, [Periodizer](app/Services/Run/Plan/Periodizer.php) records the floor it set aside on the week's `PlanAdaptation` row as `volume_floor_km`. The Plan tab's adaptation detail then ends with one plain sentence naming that floor. There is no narration change and no LLM call. A taper week the adapter leaves alone records nothing.

**6. The floor applies at once, but increases wait for scored load.** The guard judges TRIMP-derived load: monotony and strain over seven days, and ATL, CTL and form over the 42-day chronic window. Summary-first ingest writes a run's distance at once, so the floor's input is there from the first sync. The run's TRIMP only arrives with hydration, and the guard reads an unscored run as no signal. A race season opened while any run dated inside that 42-day window still awaits hydration ([HydrationBacklog::awaitsHydrationBefore()](app/Services/Run/Ingest/HydrationBacklog.php)) is stamped `seasons.increases_held`. While held, the block runs flat: 1.0 outside its recovery and taper dips, with no ramp and neither long-run target floor. The volume floor is solved over its training weeks alone, so each one matches the athlete's mean. A floor held as a mean across the dips would push the training weeks above habit, which is exactly what the hold forbids. Every regeneration records the hold on the week's `PlanAdaptation` row as `increases_held`, and the Plan tab's detail line says the build is waiting for the recent runs to be scored. Only a regeneration can release the hold ([PlanInputsGatherer](app/Services/Run/Plan/PlanInputsGatherer.php) calls `SeasonService::releaseHeldIncreases()`), so the multipliers it stamps and the baseline every render reads flip together. A page load never releases it. The trigger already exists: the Monday `plan:regenerate`, or any earlier regeneration (a manual replan, a race or preference save, the onboarding chain's `KickoffRecapsJob`), once the window is scored.

## Consequences

For the audited athlete and the same twelve-week block, the plan now averages 26.83 km/week, where it averaged 22.05 km. The long run climbs 10.4, 11.2 and 12.0 km and holds 12.0 through Peak. The biggest week is 32.4 km, and the long-run goal is 12 km, which the plan prescribes four times.

- **Week one rises.** The floor lifts the whole block, so the first week sits above the six-week anchor: 28.2 km against 24.4 for the audited athlete. That is 9% above their twelve-week mean. The readiness floor still divides by the ramp's peak, so the first long run is a starting point rather than the target itself, but a short block has little ramp to divide by.
- **A short marathon block reaches its cap early.** With almost no ramp to divide by, the 30 km readiness target bounded by half the week becomes the long run from the first week.
- **The guard is only as sensitive as its thresholds.** Replaying the audited athlete's own flagged week into the current week reads `fatigued` against today's fitness, not `overreaching`, so it clamps today's session through [[readiness-clamp-is-advisory]] but does not deload the week. Only at 1.25 times that load does the form reach `overreaching`, and then the plan deloads and says so.
- The floor still gives way to the race-distance band and the time-on-feet cap, and that shortfall is not recorded.
- **While held, a block averages under its floor.** Its training weeks sit at the mean and its dips sit under it: the audited athlete's held block would run 25.8 km training weeks, a 9.6 km flat long run, and a 22.91 km mean across its eleven full weeks. The released plan replaces it at the first regeneration after hydration, which can be up to a week later if nothing else regenerates first.
- **A run hydrated without heart rate never holds anything.** It no longer awaits hydration, so the guard stays as blind to it as [[unscored-load-is-null-not-zero]] already leaves it.
- **A held season's goals come from the held plan,** so the long-run goal sits at or below what the released plan builds to.

## Clarifications (PR #1027, 2026-09-18)

**The realised ceiling staying at 1.1556 is deliberate, not a defect.** Rule 2 moves the deload off the last Build week, but a twelve-week block still has only three Build weeks, so the move adds no compounding step — the ceiling is bounded by block length, not by the deload's position. The extra volume in Consequences comes entirely from rule 1's floor. A steeper ramp on top of a raised floor was considered and rejected: it would stack load for an athlete with an `overreaching` week in their history. A future audit should not re-flag this number.

**The volume floor is a block average, except while held.** Rule 1's floor is solved over the block's mean, so Build weeks sit above it to offset the deload and taper dips — see week one at 28.2 km in Consequences. While increases are held under rule 6, the floor is solved per training week instead, so no training week exceeds habit.

**Deload weeks dip the long run.** Rule 3's climb-or-hold runs between deloads, not through them: a deload, scheduled or reactive, still drops the long run, and the climb toward the readiness floor resumes on the next Build week.

## See also

- [[plan-volume-anchors-on-weekly-mean]]: the anchor the floor sits beside
- [[the-plan-follows-the-coaching]]: the recovery-week cadence the second rule amends
- [[the-block-opens-on-a-computed-date]]: the readiness goal the fourth rule replaces
- [[plan-periodizer]]
