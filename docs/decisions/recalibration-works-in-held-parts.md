---
title: Recalibration works in parts that nothing reads until the last one
description: A queued recalibration works out 25 runs per job into a holding table, and one last job moves them all onto the history, weeks and plan together
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-25
code_refs:
  - app/Jobs/Run/RecalibrateTrainingHistoryJob.php
  - app/Services/Run/Plan/PlanRecalibrationService.php
  - app/Services/Run/Plan/RecalibratedSummaries.php
---

# Recalibration works in parts that nothing reads until the last one

**Status:** Accepted (2026-12-25). Supersedes [[plan-recalibration-retry-window]] and the atomic single job in [[plan-recalibration-job-horizon]].

## Context

One job decoded and recomputed every stored run in one transaction. It took about ten seconds at 643 runs, held its locks throughout, and a history too long for the 120-second timeout failed without progress. Writing recomputed runs back batch by batch would fix the time, but the weeks and the plan would then read a history measured under two sets of zones.

## Decision

- [RecalibratedSummaries](app/Services/Run/Plan/RecalibratedSummaries.php) works out 25 runs per job and holds the results, with the record times each one gives, in `recalibrated_summaries`, which nothing else reads. Each job queues the next.
- Once no run is left, one last job moves the held results onto the runs, rebuilds the weeks, regenerates the plan and marks the recalibration complete, all in one transaction.
- A held result counts only for the zones it was worked out under and for the recalibration in progress. Zones that change halfway, or an abandoned recalibration, make it count as missing, so it is worked out again.
- Storing a run's detail or streams, or correcting it from a summary sync, drops its held result, so a run synced halfway is worked out from its new data.
- Every job keeps the ten-minute retry deadline and the cap of three exceptions. A job that waits for a lock does not spend that cap.
- The foreground command runs the same parts in one transaction, so its dry run still leaves nothing behind.

## Consequences

- A failed or repeated job changes nothing an athlete can see, and the next attempt continues from the runs already held.
- The length of a history adds jobs, not time per job. Only the last job grows, with the number of runs and weeks to write.
- The Plan tab shows its pending notice until the last job, as it did for the single one.
