---
title: Recent single-run capacity stages long-run progression
description: Planned Long sessions may rise at most ten percent above the longest completed run in the prior thirty days, without changing the weekly-volume baseline.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-09-21
code_refs:
  - app/Actions/Run/Plan/ResolveRecentLongestRunAction.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Services/Run/Plan/SegmentGenerator.php
  - app/Services/Run/Plan/PlanRenderer.php
---

> **Partly superseded (2026-10-02) by [[a-season-averages-its-anchor-and-no-session-outruns-recent-capacity]].** The ceiling now bounds every running session, not only `Long`, and with no recent run it is the cold-start long run, not absent. The rest of this decision stands.

> **Partly superseded (2026-10-09) by [[a-race-floor-solves-under-the-session-caps]].** When a race block's volume floor binds, the baseline now rises so uncapped sessions carry the km the cap removes; the cap itself is unchanged.

> **Partly superseded (2026-12-17) by [[only-the-long-run-reaches-for-the-race-distance]].** The half-the-week safeguard is gone. The race band and time on feet remain, and this 110% cap stages the long run toward them.

# Recent single-run capacity stages long-run progression

**Status:** Accepted (2026-09-21)

## Context

The trimmed weekly mean correctly describes normal training, but a race-readiness floor can still make the first Long session much farther than any run the athlete recently completed. Weekly capacity and single-session capacity are different signals.

## Decision

> **Superseded in part (2026-10-18), #2191:** the thirty days now end before the plan date, so a run on that day never resizes its own session.

[TrainingBaseline](app/Services/Run/Plan/TrainingBaseline.php) reads the longest completed run in the thirty days through the plan date and exposes 110% of it as `long_run_progression_cap_km`. [SegmentGenerator::coreKmFor()](app/Services/Run/Plan/SegmentGenerator.php) applies that ceiling only to `Long`; the weekly-volume-derived baseline and the distances of Tempo, Interval and Easy sessions do not move.

The existing race-distance, time-on-feet and half-the-week safeguards remain independent, so the tightest Long ceiling wins. With no recent run, the progression ceiling is absent and the conservative cold-start baseline remains usable. A very short recent run cannot push a Long below the existing 3 km minimum.

## Consequences

- Race-readiness floors are approached through completed Long sessions instead of becoming a first-week jump.
- A recent outlier can relax this progression guard, but cannot bypass the existing safeguards or change the trimmed weekly baseline.
- Summary-ingested runs already carry exact distance and date, so the signal does not wait for stream hydration.

## See also

- [[plan-volume-anchors-on-weekly-mean]] — the weekly baseline stays representative
- [[a-race-block-never-prescribes-below-habit]] — the race floors this guard stages
- [[plan-periodizer]] — how the cap reaches every rendered Long session
