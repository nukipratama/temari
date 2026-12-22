---
title: A moved race leaves an ordinary day behind
description: When a race moves away from a day that is today or past, that day becomes an easy day of the distance run on it, or a rest day when nothing was run, and is graded as that; a cancelled or replaced race keeps its race day.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-22
code_refs:
  - app/Services/Run/Plan/RaceGoalService.php
  - app/Services/Run/Plan/ComplianceScorer.php
  - app/Services/Run/Plan/EffectiveSession.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Models/PlannedSession.php
  - tests/Feature/Plan/RacePostponementPlanTest.php
---

# A moved race leaves an ordinary day behind

**Status:** Accepted (2026-12-22). Extends [[a-race-event-keeps-its-season]].

## Context

A postponement revises the race in place and rebuilds the plan from today on. The day the race left was not part of that. A past day kept `session_type = race` and the race distance, so a shorter run on it stayed graded as a partly finished race. On race day itself the rebuild gave the day an unrelated session, and the run was still graded against the race the athlete had been shown that morning ([[grading-follows-shown-advice-and-actual-stimulus]]).

## Decision

- **The day becomes what was run.** When a race moves away from a day that is today or past, the day turns into an easy day of the distance run on it, graded done, or a rest day when nothing was run. [RaceGoalService](app/Services/Run/Plan/RaceGoalService.php) `revise()` does it through [ComplianceScorer](app/Services/Run/Plan/ComplianceScorer.php) `settleMovedRace()`, whether or not the day was already graded.
- **The distance lives on the row.** `planned_sessions.race_moved_ran_km` holds the km run, zero on a rest day, and null on every other day. It sizes the day everywhere through [EffectiveSession](app/Services/Run/Plan/EffectiveSession.php), takes no share of the week's easy volume, and tells the scorer to ignore the race that was shown.
- **The day follows its runs.** A run that lands after the postponement, or one deleted from the day, settles it again.
- **Regeneration leaves it alone.** A race postponed on its morning leaves today a rest day, which the rebuild plans around. An athlete can still move a session onto it, and that clears the column.
- **Only a move does this.** A cancelled or replaced race keeps its race day and its grade.

## Consequences

- The day keeps its Taper phase, so [[a-race-moved-past-its-taper-rebuilds-a-week-before-tapering-again]] still counts the weeks tapered, and the resume ceiling, which reads the weekly snapshots, does not move.
- The season's quality goal stops counting the day. It counts as a completed session or a rest day instead.
- Days left behind by earlier postponements are settled once by a migration that reads `race_goal_changes`, including a race day the rebuild had already given another session.
