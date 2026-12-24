---
title: Personal records
description: The /records screen for every distance and best-pace PR and how each came down, the personal_record_steps history behind it, and the Trends tiles and Profile card that open it.
tags: [feature, records]
status: living
reviewed: 2026-12-24
code_refs:
  - app/Http/Controllers/RecordsController.php
  - resources/js/pages/Records/Index.tsx
  - resources/js/pages/Records/Show.tsx
  - resources/js/components/records/RecordStaircase.tsx
  - resources/js/hooks/useChartZoom.ts
  - resources/js/components/collection/ChartRangeChips.tsx
  - resources/js/lib/records.ts
  - app/Http/Controllers/ProfileController.php
  - app/Models/PersonalRecord.php
  - app/Models/PersonalRecordStep.php
  - app/Services/Run/Metrics/PersonalRecords.php
  - app/Enums/PrCategory.php
  - resources/js/components/trends/RecordTiles.tsx
  - resources/js/components/profile/RecordsCard.tsx
---

# Personal records

PRs are detected during ingest and stored in `personal_records`. They have had four homes: a
standalone `/records` scoreboard (retired), a **Personal Bests** panel on `/trends` (**cut**, because the prototype's Trends screen draws four blocks and a personal-bests table
is not one of them), **[[profile]]'s progression charts** (replaced by a records card), and, since 2026-12-20, a `/records`
screen again. The owner brought it back knowingly (#2779): eleven records were stored and only
four were drawn, as weekly bests rather than the PRs themselves.

The `/badges` route still 404s. The Indonesian-named `/rekor` redirect that used to point at
`/trends` was deleted along with every other legacy redirect.

## System dependencies

- **Gamification** — PRs are detected during ingest by [[gamification]]; nothing here writes them.

## History

`personal_records` keeps only the current best per category, so every run that lowers a record
also writes a [PersonalRecordStep](../../app/Models/PersonalRecordStep.php) (`personal_record_steps`):
a category's steps, oldest first, are how that record came down. [PersonalRecords](../../app/Services/Run/Metrics/PersonalRecords.php)
writes them in `updateIfFaster` and rewrites them in `rebuildForUser`, which replays once more
after it commits if a run committed meanwhile changes them. An older run that arrives late and
beats the record drops the later-dated steps it outruns, so the steps keep falling. One that is
slower than today's record but was a record on its own date gets no step until the next rebuild
(a run deletion, a re-ingest, or the settle after a backfill).

Storing was chosen over re-walking every run on read (2026-12-20): the walk ran 120 ms at 243 runs
and 466 ms at 1,053 runs locally, linear in runs. The prod athlete with the most runs had 196 runs,
which took 58 ms on 2026-10-05. The `2026_12_20_100100_backfill_personal_record_steps` migration
rebuilt every athlete's records once to write their past steps.

## Screens

They belong to Trends ([[trends-leads-with-long-term-load]]): pushed screens whose back chevron goes from a record
to the list, and from the list to Trends (`BACK_TARGETS` in [nav](../../resources/js/lib/nav.ts)). Both are served by [RecordsController](../../app/Http/Controllers/RecordsController.php) and routed on the
`PrCategory` enum, so an unknown category 404s.

- **`/records`** ([Records/Index](../../resources/js/pages/Records/Index.tsx)): two cards,
  "distances" (1 km to marathon) and "best pace held" (5 to 60 min), each row the best and the
  date it was set, opening its detail. A record not set yet is a muted "not yet" row that says
  what sets it ("run 42.2 km"), with nothing to open. Labels and those hints live in
  [lib/records](../../resources/js/lib/records.ts).
- **`/records/{category}`** ([Records/Show](../../resources/js/pages/Records/Show.tsx)): the number
  first (the record, the date, its gain over the record before), then
  [RecordStaircase](../../resources/js/components/records/RecordStaircase.tsx), then every record
  run newest first, each opening its run. A pace window reads the same in pace per km. A run
  opened from here goes back to this page at the scroll it left, not to History.

The staircase spans all time, from the first record to today. It steps down at every record,
because a faster time sits lower. Faint dots behind it are the best of each of the last 26 weeks, each on the day it was run,
and the active race's goal time is a dashed line on the matching distance only. A week whose best
was a record run is drawn as the record alone. The chart is one slider, as the old journey chart
was: a tap, a drag or a hover picks the nearest marker or dot on screen, and the arrow keys step
through them in date order. The pick shows a dark tooltip ("16 dec 2026 · PR · 58:00") whose
"open run →" link, with a 44px hit area, is the only way from the chart into the run. A tap only
picks: the link ignores the click of a press that began on the chart, since the tooltip can open
under the finger. The weekly bests are a deferred prop (`form`) computed on read
from `PersonalRecords::categoryValues`, the same per-run values the steps come from, so a dot never
sits below the record it trails. Reading only the last 26 weeks keeps that walk bounded
whatever the athlete's history, and a record not set yet skips it.

The chart zooms on its dates, as the Trends charts do: 3M, 6M and 1Y chips (only those shorter than
the record's history, plus "all"), two fingers on touch, ctrl or ⌘ + scroll on desktop, and +, - and
0 on the focused chart. The pieces are shared: [useChartZoom](../../resources/js/hooks/useChartZoom.ts)
holds the window and its gestures, and [ChartRangeChips](../../resources/js/components/collection/ChartRangeChips.tsx)
the chips. The y range refits to what is in view, so a zoom into recent weeks spreads their dots, and
the arrow keys pull the window along. A one-finger drag stays the scrub and a vertical scroll stays
the page's. The window is kept in Inertia's history state, so it survives "open run →" and back but
not a fresh visit.

[[trends]] shows the 5K, 10K, half and marathon bests in
[RecordTiles](../../resources/js/components/trends/RecordTiles.tsx), each opening its record, with "all 11" to
`/records`. [[profile]] opens them too, from its
[RecordsCard](../../resources/js/components/profile/RecordsCard.tsx): the 5K, 10K, half and
marathon bests from `personal_records`, each tile opening its record. It replaced the weekly-best
journey chart.

PR categories cover **1K / 5K / 10K / 15K / Half / Full Marathon** (distance) plus five
best-effort time windows (pace), declared in [PrCategory](../../app/Enums/PrCategory.php).

## Notes

- **The retired scoreboard's extras stay out.** It computed a featured PR's splits, weather,
  location, a "you're N seconds off sub-X" milestone delta and an AI-narrated PR line. The new
  screen brings back none of them, nor a link from a run's "New PR" moment to its record.
- `TrendsController` no longer ships `distanceRecords` / `paceRecords`.
