---
title: A rep is a lap near the fastest pace
description: IntervalDetector reads a lap as a rep when it runs within 20% of the fastest lap, merges back-to-back rep laps into one rep, and drops stub laps under 50 m or 15 s wherever laps are read.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-18
code_refs:
  - app/Services/Run/Metrics/IntervalDetector.php
  - app/Services/Run/Metrics/StreamSummary.php
  - app/Services/Run/Ingest/KmSplitBuilder.php
  - app/Services/Run/Story/Card/CardFacts.php
  - app/Services/Run/Plan/SessionIntentJudge.php
  - app/Services/AI/Agent/Tools/LapsTool.php
---

# A rep is a lap near the fastest pace

**Status:** Accepted (2026-12-18), #2720. Partly supersedes [[a-quality-day-is-judged-on-every-block]]: back-to-back rep laps merge into one rep instead of rejecting the run.

## Context

A structured 7 × 400 m session with 2-minute walks, one lap per rep and recovery, was not detected as intervals. The detector called a lap work when it ran at or below the midpoint of the fastest and slowest lap, so the walks (about 12 to 14 min/km) pushed the midpoint to about 9:24/km and the 7:04 warm-up counted as a work lap beside rep 1; a 14 m, 5 s lap the watch saved on stop did the same beside the last rep. Adjacent work laps rejected the whole run, so the caption had no `rep_count`, the card fell back to km bars and the run read as a workout from heart rate alone.

## Decision

- **A rep is a lap within 20% of the fastest lap's pace** (`IntervalDetector::REP_WITHIN_FASTEST`), however slow the recoveries are. The 45 s/km spread gate (`REP_PACE_GAP_SEC`) and the plain-kilometre-grid rejection stay.
- **Back-to-back rep laps are one rep.** `IntervalDetector::reps()` returns each rep as the lap positions it spans, a rep split by an extra lap press merging back into one; `detect()` keeps returning the flat list of rep laps. Fewer than two reps is no structure, which also rejects a steady run with one fast lap.
- **Laps under 50 m or 15 s are dropped** by `KmSplitBuilder::isTinyLap()`, applied where laps are ingested (`KmSplitBuilder::usableLaps()`) and where stored laps are read (`StreamSummary::laps()`), so runs already stored get the filter without a rewrite and the detector, the narrator's `LapsTool`, the judge and the card all see the same laps.

[[session-intent-reads-the-plan]], [[a-quality-day-is-judged-on-every-block]] and [[a-day-is-graded-on-distance-and-intent]] call the detector; none of them states the midpoint rule.

## Consequences

- Recoveries run as a jog close to rep pace (within 20% of the fastest) read as reps too and merge into one block, so such a session reads as no structure. Walks and easy jogs are far enough off.
- [[session-intent-reads-the-plan]]'s judge now scores a merged rep on its total time and pace.
- A run with a manual lap press at every stop (long fast laps between short slow ones) reads as reps, not pauses. The owner accepted this on 2026-12-18 and added no minimum-recovery rule: it needs a press at each stop, which auto-pause and auto-lap don't produce.
