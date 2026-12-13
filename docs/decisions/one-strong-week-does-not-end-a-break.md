---
title: One strong week does not end a break
description: A return from a break dates the break from the last week at 75% of the established level whose trailing six-week mean was there too, so one strong week after a low stretch neither ends the break nor stops the ramp.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-14
code_refs:
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Services/Run/Plan/SeasonService.php
  - tests/Unit/Services/Run/Plan/TrainingBaselineTest.php
  - tests/Unit/Services/Run/Plan/SeasonServiceTest.php
---

# One strong week does not end a break

**Status:** Accepted (2026-12-14). Partly supersedes rule 2 of [[a-return-from-a-break-ramps-back-to-the-established-level]] (how the break length is counted). Everything else in that decision stands.

## Context

The break length was the whole weeks since the athlete's last single week at 75% of their established level. After the ramp shipped and plans were regenerated, an athlete plainly returning from a break got no ramp:

- Established level 19.8 km/week, so the trigger is 14.85 km.
- Trailing six-week trimmed mean 8.2 km.
- 18–25 km weeks in Jul–Aug, 0–10 km weeks from September to early December, then one 16.8 km week.

That last week cleared the trigger, so the break counted 0 weeks and `SeasonService::rampBackFromBreak()` stopped at its "break under a week" guard. The season anchor stayed at the 6.95 km/week it froze during the low stretch. This was measured on production with `TrainingBaseline::establishedLevelKm()`, `trailingWeeklyVolumeKm()` and `weeksSinceKm()`.

## Decision

The break is dated from the last week that was at or above the trigger **while its trailing six-week mean was too** ([TrainingBaseline::weeksSinceKm()](app/Services/Run/Plan/TrainingBaseline.php)). The window is trimmed the same way as the anchor's, and a plain mean is used under three weeks.

- A week at the level inside an at-level stretch still ends a break exactly where it did before. The existing cases of 4, 6 and 10 weeks keep their lengths.
- A strong week whose trailing mean is still low, which means one big week after a lull, is skipped. The break reaches back to the last time the athlete was at the level: 15 weeks for the athlete above, which starts their ramp at a third of the level.
- When no week passes both tests, which can happen with spiky weeks, the break is dated from the last week whose trailing mean reached the trigger. The established level comes from such a window, so an armed return never falls through to the whole 26-week lookback.

## Why

The arming test already reads the trailing mean, not a single week. The break length now uses the same measure, so the two can't disagree. A coach reads one big week after months of low volume as the start of a return, not as its end.

Measuring the break purely by the trailing mean was rejected. The mean lags, so it would shorten every real break by about two weeks and move short breaks into Daniels' shorter categories.

## Consequences

- The athlete above starts the ramp on the next regeneration. Their anchor rises from 6.95 km to the larger of the trailing mean and the first step.
- Rollout: after deploy, the owner runs `plan:regenerate`.
