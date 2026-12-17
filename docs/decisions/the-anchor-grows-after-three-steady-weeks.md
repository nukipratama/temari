---
title: The anchor grows after three steady weeks
description: A season's anchor rises mid-season to the level an athlete has held for three steady weeks, read against what the plan asks from the current level before the thirty-minute floors, so running a Build ramp as written never counts as outgrowing it.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-17
code_refs:
  - app/Services/Run/Plan/AnchorGrowth.php
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/ComplianceScorer.php
  - app/Services/Run/Plan/MakeUpService.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Models/Season.php
  - app/Models/PlannedSession.php
  - database/migrations/2026_12_18_000000_add_anchor_moved_on_to_seasons_table.php
  - database/migrations/2026_12_18_000001_add_unfloored_km_to_planned_sessions_table.php
  - tests/Unit/Services/Run/Plan/AnchorGrowthTest.php
---

# The anchor grows after three steady weeks

**Status:** Accepted (2026-12-17). Decision #2681, built in #2688. Partly supersedes [[the-arc-is-anchored-once]] (the anchor never moves up mid-season) and rule 6 of [[a-return-from-a-break-ramps-back-to-the-established-level]] (the anchor stays put once the ramp ends).

## Context

The anchor was frozen at the season's start. Outside a return from a break it only moved down, so an athlete in a race block who ran more every week was never asked for more. A finished return ramp froze again at 75% of the old level, whatever the athlete ran next.

[[the-arc-is-anchored-once]] refused to re-anchor upward for a good reason: a rising trailing mean can be the Build ramp working, and anchoring to it applies the ramp a second time.

## Decision

**1. Three steady weeks raise the anchor** ([AnchorGrowth::levelKm()](app/Services/Run/Plan/AnchorGrowth.php)). They are counted from the season's start or the week the anchor last moved (`anchor_moved_on`), whichever is later, over whole weeks only. A week is steady when the athlete ran at least 90% of its prescribed distance and its easy running did not go over the cap by the adapter's own test (`PlanAdapter::ranTooHard()`). A recovery week is passed over. A short week, a hot week, a taper week or a week with no plan ends the run. *Convention:* three weeks. *Heuristic:* 90%.

**2. Each week is compared with what its level asked for, before the floors.** When a day is first graded, `planned_sessions.unfloored_km` records what the season's level alone asked of it, without the thirty-minute floors, the 110% cap or a readiness ease, and with the long run as far past that level as the race pulled it ([ComplianceScorer::verdictsFor()](app/Services/Run/Plan/ComplianceScorer.php)). A later regrade keeps that figure, unless a make-up puts another session on the day ([MakeUpService](app/Services/Run/Plan/MakeUpService.php)). The distance run, as a share of the week's total, is how far the athlete stands above the level, and the anchor rises by the middle of the three shares.

- An athlete who runs a Build ramp exactly as written scores 1.0 every week, so nothing compounds.
- An athlete whose week the floors lift above a low anchor scores above 1.0 by following it, so the anchor catches up with the week they already hold.
- A later change of race, weekly sessions or pace never re-reads a graded week, so the change itself never counts as growth.

**3. The middle week decides, not the mean,** so one big week changes nothing.

**4. The next training week asks for at most 20% more than the middle week's distance,** Build multiplier included. A level that would ask for more is lowered until it fits. The limit is on the week, not the anchor, because the floors can hold a week well above a low anchor.

**5. A race season's `volume_floor_km` rises with the anchor.** The block is sized from the floor, so raising the anchor alone would change nothing.

**6. Growth waits** while the season holds its increases for unscored load, during a return ramp, and once only recovery and taper weeks are left. When a ramp ends, three new weeks are counted from that Monday.

**7. Only a regeneration grows the anchor** ([SeasonService::growAnchor()](app/Services/Run/Plan/SeasonService.php)), so the stored rows and the baseline change together. A page load or an ingest reconciliation leaves the anchor to the next regeneration.

## Why

- **The week-to-week evidence is mixed.** [[coaching-evidence#Frandsen2025]] found no link between week-to-week increases and injury. [[coaching-evidence#Damsted2019]] found more injuries after 20–60% increases at day 21 only, and [[coaching-evidence#Nielsen2014]] a non-significant rise past 30%. The 20% limit takes the cautious side.
- **Three weeks is coaching practice,** not a tested threshold: Daniels holds a load for three to four weeks ([[coaching-evidence#Daniels2022]]).
- **The single-run rule still carries the safety claim.** The 110% cap applies to every session at the new level.

## Rejected

- **Sizing past weeks from today's baseline:** changing the weekly sessions or the race made weeks run as written look outgrown, by up to about 5 km on a 30 km anchor, and correcting for it still missed weeks the floors bind.
- **Restarting the count on a settings change:** misses a weekly session count that drifts on its own, read from recent runs when the athlete has set none.
- **Anchoring to the plain average of the three weeks:** compounds the Build ramp, and lifts a goal-less season whose build weeks sit above its own average by design ([[a-goalless-arc-does-not-ramp]]).
- **Two weeks:** a short burst of motivation would raise the plan.
- **Four weeks, after each recovery week:** too slow for an athlete coming back.
- **Asking the athlete first:** their running already shows they can hold it.

## Consequences

- A day graded before `unfloored_km` existed has none, and its week ends the run. Growth therefore starts three steady weeks after the deploy at the earliest.
- A run with no heart-rate data gives no sign of running hot, so a week of them counts as kept easy, as it does for the adapter.
- A time trial's distance is fixed, so its week shows a smaller share. The middle of three weeks absorbs one.
- The season's goal targets keep the figures they opened with.
