---
title: A volume step is told once a week
description: Growth, a comeback step or a drop in the season's level sends one message a week, together with that week's time trial. Recovery weeks, level corrections and moves the week's size doesn't show stay silent.
tags: [decision, run, plan, notifications]
status: accepted
reviewed: 2026-12-17
code_refs:
  - app/Services/Run/Plan/WeekSizeExplainer.php
  - app/Services/Run/Plan/WeekNews.php
  - app/Services/Run/Plan/PlanChangeNotice.php
  - app/Notifications/PlanWeekNotification.php
  - app/Enums/PrescriptionReason.php
  - tests/Unit/Services/Run/Plan/WeekSizeExplainerTest.php
  - tests/Unit/Services/Run/Plan/PlanChangeNoticeTest.php
---

# A volume step is told once a week

**Status:** Accepted (2026-12-17). Decision #2685, built in #2693. Builds on [[the-plan-explains-its-size-in-fixed-wording]].

## Context

The plan now grows, climbs back from a break and drops with the athlete, and none of it was announced. A time trial appeared in the week without a word. A changed session was announced with the engine's internal reason.

## Decision

**1. What counts as a step** (owner choice, except where marked):

| Move | Told |
|---|---|
| the level grows after three steady weeks, or a comeback ends | yes |
| a comeback step that moves the level | yes |
| the level drops | yes, in a recovery week too |
| a recovery week that shows its cut, with no drop | no, it is planned and the page says so |
| any move in a taper week that shows its cut | no, the taper sets the week's size (implementation choice) |
| a level raised by a volume floor filled in late | no, it corrects the level |
| a level set by a season that opened this week | no, the athlete usually set it off themselves (implementation choice) |
| a move the week doesn't show, under the thirty-minute minimum or short recent runs | no |

**2. The title is the line Plan shows that week,** so the two never disagree. A drop in a recovery week is the one exception: the line names the recovery, but the level stays down after it and nothing else would say so.

**3. A time trial is told on its week's Monday,** with what it is for and what it replaces. When the level moved in the same week, both go in one message.

**4. One message a week.** The claim is taken before sending and never given back.

**5. One set of copy.** The engine's reasons are an enum that owns its lines. The page and the notifications both read them, and TypeScript holds none.

## Rejected

- **Announcing every level move:** a runner on the minimums would hear "your plan moved up" above an unchanged week.
- **Saying the trial only in the app:** an all-out effort is worth knowing about before its day.
- **A message for each piece of news:** two pings on one Monday.

## Consequences

- A step that lands in a week whose message has already gone out is not told.
- A step found after the week was written is told without the week's trial, since a trial added then has its own changed-session message.
- A rebuild the athlete sets off announces nothing itself. If it moved the level, the next ingest that week does.
- The Monday rebuild runs inside quiet hours, so the message arrives when they end ([[quiet-hours-hold-every-notification]]).

## See also

- [[plan-periodizer]]
- [[notification-inbox]]
