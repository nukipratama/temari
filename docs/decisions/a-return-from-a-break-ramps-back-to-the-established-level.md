---
title: A return from a break ramps back to the established level
description: When the trailing weekly volume falls under 75% of the athlete's established level, the season anchor climbs back to that level in Daniels' return-from-time-off steps, frozen at the ramp's start and climbed only after a followed week, instead of staying at the post-break mean.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-14
code_refs:
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Models/Season.php
  - database/migrations/2026_12_14_000000_add_return_ramp_to_seasons_table.php
  - tests/Unit/Services/Run/Plan/SeasonServiceTest.php
  - tests/Feature/Plan/EasyRunFloorPlanTest.php
---

> **Partly superseded (2026-12-14) by [[one-strong-week-does-not-end-a-break]].** Rule 2's break length now counts from the last week at 75% of P whose trailing six-week mean was there too. The rest of this decision stands.

> **Partly superseded (2026-12-17) by [[the-anchor-grows-after-three-steady-weeks]].** Once the ramp ends, the anchor keeps growing with the athlete instead of staying where the ramp left it.

> **Partly superseded (2026-12-19) by [[a-return-from-a-break-brings-the-race-floor-down]].** Rule 7's "the ramp moves the weekly anchor only" no longer holds for a race season: a return also brings its volume floor down to the trailing mean. The rest of this decision stands.

> **Partly superseded (2026-12-19) by [[a-return-from-a-break-follows-its-steps-from-a-held-level]].** Rule 1's level counts only a window held for three weeks. Under rule 6, the trailing mean counts only when the ramp starts, and the ramp ends after its last step only.

# A return from a break ramps back to the established level

**Status:** Accepted (2026-12-14). Decision #2634, built in #2639. Partly supersedes [[the-arc-is-anchored-once]]: a return from a break also moves the anchor mid-season, upward.

## Context

The season anchor is the trailing six-week trimmed mean, frozen at the season's start and moved mid-season only down, past a collapse ([[the-arc-is-anchored-once]]). An athlete coming out of a lull is anchored at the lull. The measured two-run athlete of [[an-easy-run-lasts-at-least-thirty-minutes-and-easy-days-share-the-week-evenly]] ran about 19.5 km a week in July and August and about 7 km a week from September to November, so the plan treated that summer fitness as gone and rebuilt from 7 km by the normal ramp.

## Decision

**1. The established level P** is the highest six-week trimmed mean in the athlete's last 26 logged weeks ([TrainingBaseline::establishedLevelKm()](app/Services/Run/Plan/TrainingBaseline.php)), the same trimmed mean the anchor uses. *Heuristic:* the 26-week lookback has no source.

**2. The ramp applies while the trailing volume is under 75% of P.** *Heuristic:* the 75% trigger has no source. It starts only while the season's anchor is under 75% of P too, so a finished ramp, which leaves the anchor at P, does not start again while the trailing mean catches up. The break length is the whole weeks since the athlete's last week at or above 75% of P ([TrainingBaseline::weeksSinceKm()](app/Services/Run/Plan/TrainingBaseline.php)). A break under a week starts no ramp, matching Daniels' first category, which needs no adjustment.

**3. The steps follow Daniels' return-from-time-off table** ([SeasonService::rampBackFromBreak()](app/Services/Run/Plan/SeasonService.php)). *Convention, from secondary sources only:*

| Break | Steps, share of P | Each step lasts |
|---|---|---|
| 1 to 4 weeks (6–28 days) | 50%, then 75% | half the break, rounded up to a whole week |
| 5 to 8 weeks | 33%, 50%, then 75% | a third of the break, rounded up |
| over 8 weeks | 33%, 50%, 70%, then 85% | 3 weeks |

The ramp ends at 100% of P. Up to eight weeks the rows follow excerpts of the third edition, where the return lasts as long as the break ([[coaching-evidence#Daniels2014]]). Past eight weeks they follow a summary of the fourth edition's 3-week blocks ([[coaching-evidence#Daniels2022]]). Neither table was checked against the book; only secondary excerpts and summaries were read, and no copy of the book was used. **The two editions disagree past eight weeks**, so that row is the less certain one. Rounding a step up to a whole week, so the return never runs shorter than the break, is this app's choice.

**4. A step climbs only after a followed week.** Once a step has run its weeks, it climbs when the athlete ran at least 75% of what the last week prescribed (`followedPrescription()` over one week). A missed week holds the step.

**5. The ramp's state is frozen on the season** (`return_level_km`, `return_break_weeks`, `return_step`, `return_step_started_at`). The break length cannot be read again mid-ramp: the 33% and 50% steps sit under 75% of P themselves, so "weeks since the last week at 75%" would keep growing and push a short break into a longer one. Frozen, the ramp never falls back to an earlier step. A new season, at rollover or after a mode switch, takes the old season's ramp state with it and carries on from the same step.

**6. The anchor is the largest of the current anchor, the trailing mean and the step's share of P**, so following the plan never lowers it, as [[a-season-averages-its-anchor-and-no-session-outruns-recent-capacity]] already holds. It is written through `SeasonService::reanchorIfCollapsed()`, the existing mid-season anchor path, after the collapse rule runs, and when a new season takes over a ramp. The ramp ends and its state clears when it passes its last step (the anchor is then at least P), or once the trailing mean is back to 75% of P on its own.

**7. What still wins.** The ramp moves the weekly anchor only. The 110% single-run cap ([[coaching-evidence#Frandsen2025]]) still bounds every session, and the load guard still applies, so a ramp step never spikes a single run.

## Consequences

- The measured two-run athlete (P 19.5 km, a 14-week break) starts at 33% of P, about 6.4 km, under their 6.95 km trailing mean, so the anchor stays 6.95 km ([EasyRunFloorPlanTest](tests/Feature/Plan/EasyRunFloorPlanTest.php)). It then steps to 50%, 70% and 85% of P, about 9.8, 13.7 and 16.6 km, three weeks a step while they follow the plan, and reaches 19.5 km.
- The ramp is a return to the athlete's own established level, so it can climb faster than the normal ramp. A step climbs only after the athlete followed the week before it.
- A race postponed after a break still meets the resume ceiling of [[a-race-moved-past-its-taper-rebuilds-a-week-before-tapering-again]]: that ceiling bounds the week's multiplier, so a ramp anchor above the post-break mean is held under it while the revision stands.
