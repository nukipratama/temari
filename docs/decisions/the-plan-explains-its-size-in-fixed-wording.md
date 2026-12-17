---
title: The plan explains its size in fixed wording
description: One rule-based line says what decides the current week's size, with the numbers one tap away. It sits on Plan every week and on Home only in a week when something changed.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-17
code_refs:
  - app/Services/Run/Plan/WeekSizeExplainer.php
  - app/Enums/WeekSizeReason.php
  - app/Models/Season.php
  - database/migrations/2026_12_18_000002_add_anchor_moved_from_km_to_seasons_table.php
  - resources/js/components/plan/WeekSizeLine.tsx
  - resources/js/components/plan/WeekSizeSheet.tsx
  - tests/Unit/Services/Run/Plan/WeekSizeExplainerTest.php
---

# The plan explains its size in fixed wording

**Status:** Accepted (2026-12-17). Decision #2685. This note covers the part built in #2691.

## Context

The engine knows why a week is the size it is, and the runner never saw it: not the level the plan is built on, the thirty-minute minimum, the comeback or the 110% cap.

## Decision

**1. One line, numbers on tap.** Plan shows it every week and Home only in a week when something changed. A tap opens a sheet with the level, the limits that bind and what makes the plan grow (owner choice, over unfolding in place or a filled panel).

**2. The line names what decides the size,** the first of these that holds:

| Reason | When |
|---|---|
| recovery week, taper | the cut makes a run shorter than a training week would, even when it lands every run on its minimum (owner choice) |
| minimum | the easy runs sit on thirty minutes, or the long run on its own minimum in a week with no easy day |
| short recent runs | a run in the last 30 days, and the 110% cap built on it keeps the week under its level, outside a race build (owner choice) |
| comeback | a return ramp sets the level |
| moved up, moved down | the level changed this week |
| building | a race block asks for more than its level, is climbing back to it after the race moved later, or has a long run still climbing under the 110% cap |
| steady | none of the above; the line gives no level, since a steady week can ask for less than it (owner choice) |

**3. The minimum comes before the comeback** (owner choice). When both hold, changing the comeback step would not change the week, so the step goes in the numbers.

**4. Home shows** a recovery week, the first taper week, the week a comeback step starts, and the week the level moves (owner choice). A build week is not a change, or the line would show most weeks of a race block.

**5. No second sizing model.** [WeekSizeExplainer](app/Services/Run/Plan/WeekSizeExplainer.php) asks `SegmentGenerator::coreKmFor()` for a day again without one limit. A limit that changes the answer binds.

**6. The season keeps the level it moved from** (`anchor_moved_from_km`). The anchor alone cannot say whether it went up or down. A new season keeps the level of the one before it, so a jump at a rollover or a race change counts as a move (owner choice). So does a race season's volume floor filled in once the history lands, when it raises the level.

## Rejected

- **Deriving the old level from last week's rows:** a build or recovery multiplier and a changed session count move them too.
- **AI text:** fixed wording is consistent and costs nothing.

## Consequences

- A season whose anchor moved before the column existed has no old level, so that week reads as steady or building.
- The "to grow" wording depends on the week. Where the minimums lift a training week above its level, running the plan as written grows it; anywhere else the runner has to do a little more than planned ([[the-anchor-grows-after-three-steady-weeks]]).

## See also

- [[plan-periodizer]]
