---
title: A new date within a week reopens a closed race
description: A new date entered up to seven days after race day moves the same race, even after the nightly close, as long as no result is recorded and no run matches it; the race keeps its season, and "add a new race" or another distance still starts a new one.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-23
code_refs:
  - app/Services/Run/Plan/RaceGoalService.php
  - app/Services/Run/Plan/RaceOutcomeMatcher.php
  - app/Services/Run/Plan/SeasonService.php
  - app/Http/Controllers/RaceController.php
  - app/Notifications/RaceOutcomeNotification.php
  - resources/js/pages/Race.tsx
  - resources/js/components/race/RaceGoalForm.tsx
  - tests/Unit/Services/Run/Plan/RaceGoalServiceTest.php
  - tests/Feature/Plan/RacePostponementPlanTest.php
---

# A new date within a week reopens a closed race

**Status:** Accepted (2026-12-23). Extends [[a-race-event-keeps-its-season]] and [[a-moved-race-leaves-an-ordinary-day]], and supersedes the new season that [[a-race-moved-past-its-taper-rebuilds-a-week-before-tapering-again]] describes for a race postponed the day after.

## Context

`plan:close-finished-races` retires a race at 00:04 the morning after its date. A new date entered before that moved the race. The same entry a few minutes later created a second race: the old one kept asking how it went, its day stayed a missed or partly finished race, and a new season opened. Athletes rarely decide on race night, so most postponements fell on the wrong side.

## Decision

- **A new date moves the closed race.** With no race active, an `update` submission reopens the athlete's latest race when its outcome is still `pending`, the distance is the same and race day is at most seven days ago ([RaceGoalService](app/Services/Run/Plan/RaceGoalService.php) `reopenable()`). It then goes through the same revision as any other move, so the day left behind is settled and the postponement is on record.
- **Anything answered stays closed.** A confirmed, not run or cancelled race has an outcome. A replaced race is never the latest one.
- **A race that was run stays closed.** When a run on race day falls within the 10% distance tolerance ([RaceOutcomeMatcher](app/Services/Run/Plan/RaceOutcomeMatcher.php) `wasRun()`), the race is not offered for a move and a new date starts a new race. The race keeps its day, its season and its pending result, and is still asked about. The owner's answer was about a race that was skipped, and setting the next race the day after running one is ordinary use. A clearly shorter run, such as an easy run instead of the race, does not count.
- **Before the close the athlete decides.** While the race is still active on or after its day and such a run exists, the form starts on "add a new race" instead of "update this race", and either can be chosen. A form opened from an offer on the page, such as a later race day, still starts on "update this race".
- **Seven days.** Hal Higdon's [plan for a cancelled marathon](https://www.halhigdon.com/training-programs/marathon-training/alternate-marathon-program/) tells runners to take one to three days or more before deciding, and plans for a replacement one, two or three weeks later. A week leaves room for that decision. It also ends in the week straight after the race, the one [[a-race-moved-past-its-taper-rebuilds-a-week-before-tapering-again]] rebuilds from the taper just run. Later than that, the athlete has trained toward no race for more than a week, and a new race is the truer reading. No study sets this number; it is a heuristic.
- **The athlete can still say it is a new race.** The Race page gives the form the closed race (`closed_race`), so "update this race" or "add a new race" is asked as it is with a race active. Another distance is always a new race here. With a race still active it is rejected, as before.
- **The season carries on.** [SeasonService](app/Services/Run/Plan/SeasonService.php) `resumeFor()` ends the season the race was trained in on the new date, clears its settled record, and deletes any season that opened after the old race day: the one without a race a rebuild opens after the close, or one a page load opened for the same race before it. Those hold only goals derived from the plan and the runs. This applies to every move made after race day, before the close or after it.
- **The ask follows the date.** The unread "how did your race go?" for the old day is marked read, one still on its way is dropped, and the athlete is asked again the morning after the new date.

## Consequences

- Only an ingested run can say the race was run. An athlete whose race is not in the app, because it was not recorded, has not synced yet, or measured more than 10% off, still sees "update this race" first and has to choose "add a new race".
- A run that syncs after the race has moved settles the old day as any other run does: an easy day of its distance, even at the race's full distance. The race stays on its new date, and nothing asks whether that run was the race.
- A race nobody moves closes, asks and recovers as before.

## See also

- [[a-race-outcome-is-confirmed-not-assumed]], [[the-plan-knows-its-race-day]]
