---
title: Trends
description: /trends — long-term load as the hero with Temari's read, then this week against last, the load balance, the race-distance records, the race in one line and the supported time over its season
tags: [feature, trends]
status: living
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Trends.tsx
  - app/Http/Controllers/TrendsController.php
  - resources/js/components/trends/TrendsHero.tsx
  - resources/js/components/trends/WeekComparison.tsx
  - resources/js/components/trends/LoadBalanceCard.tsx
  - resources/js/components/trends/RecordTiles.tsx
  - resources/js/components/trends/RaceLine.tsx
  - resources/js/components/trends/SupportedOverTime.tsx
  - app/Services/Run/Trend/TrendSnapshotWriter.php
  - resources/js/components/trends/panels/FitnessPanel.tsx
  - resources/js/hooks/useChartZoom.ts
  - resources/js/components/collection/ChartRangeChips.tsx
  - resources/js/components/ui/StatTile.tsx
  - app/Services/AI/Narrators/TrendReadNarrator.php
  - app/Services/AI/TrendReadFingerprint.php
  - app/Listeners/RefreshTrendReadOnRaceGoalChanged.php
  - app/Services/Run/Plan/SupportedTimeHistory.php
  - app/Models/PersonalRecord.php
  - app/Services/AI/AnalysisType.php
  - app/Models/Scopes/KnownAnalysisTypeScope.php
---

# Trends

The page answers one question: **am I getting fitter, and at what cost?** Server entry is [TrendsController](app/Http/Controllers/TrendsController.php)
(`__invoke`), rendering the [Trends](resources/js/pages/Trends.tsx) page. Every block but the race line is a
deferred prop. Each figure appears once on the page. Why it is laid out this way:
[[trends-leads-with-long-term-load]].

## The hero

[TrendsHero](resources/js/components/trends/TrendsHero.tsx) opens the page on a dark block, since Trends has no
single day to take an effort color from. [FitnessPanel](resources/js/components/trends/panels/FitnessPanel.tsx)
draws the long-term load line where other heroes have the ring, over the value now, the change since the range
began ("+20 since sep") and the best this year. With no history the block says so and draws nothing.

The line is one CTL series over the 365-day `ctlTrend` prop (Chart.js), with a dot on today and a dashed line at
each deload week. The dashes and the scrub cursor come from one module-level Chart.js plugin
(`fitnessOverlayPlugin`) that reads `options.plugins.fitnessOverlay` at draw time, because react-chartjs-2 only
reads `plugins` on mount; a scrub writes the cursor index there and calls `chart.draw()` from `onHover`, and the
block's label becomes that day's reading ("jan 6 · load 41"). The block is dark on both grounds, so the chart uses
the dark chart colors and the chips sit in a `data-theme="dark"` wrapper. The 900 ms first-draw tween is off under
`prefers-reduced-motion`; a range change or a zoom redraws without one (`updateMode="none"`), so a pinch tracks the
fingers. The chart zooms as the records chart does ([[records]]): 1M and 3M chips plus "1Y" for the whole series
(default 3M), two fingers on touch, ctrl or ⌘ + scroll on desktop, all through the shared
[useChartZoom](resources/js/hooks/useChartZoom.ts) and
[ChartRangeChips](resources/js/components/collection/ChartRangeChips.tsx).

### Temari's read

The `narration` prop is a single `AnalysisPayload` for the `trend_read` / `arc` row, not a per-range map. A `done`
row speaks its `title` in the hero; an untitled row (the rule-based fallback) speaks its first paragraph. The rest
opens under the hero through `read more`, inside [AnalysisStatus](resources/js/components/temari/AnalysisStatus.tsx),
which carries flag-wrong and reread. A queued or processing read says temari is thinking it over; a
pending or failed one reads "not written yet" with "try again", which calls
[useAnalysisTrigger](resources/js/hooks/useAnalysisTrigger.ts) and hides while narration is paused, since every
number on the page is current regardless of whether the sentence has been written.

[TrendReadNarrator](app/Services/AI/Narrators/TrendReadNarrator.php) picks its read from the data
(decision 8 of #2428). With an active race it answers "on track for race day?" from
`get_race_outlook` (weeks left, target against supported time, the supported time's direction this
season), the six closed weeks and plan adherence across the build. With none it reads the last six
closed weeks against the six before, with adherence over them. Either way the model names a
`reading`, a lowercase title and a 200-250 word story in 2-3 paragraphs, stored as
`NarrationContent` JSON. It reads closed weeks only, so it never repeats "this week so far" below it.

It re-narrates when a week closes, when late data lands inside a closed week, and on a race change:
[TrendReadFingerprint::forUser()](app/Services/AI/TrendReadFingerprint.php) covers the six weeks
ending last Sunday and adherence over them, plus the active race's id, distance, goal time and
date. A settled post-ingest snapshot repair, [`ai:trend-read arc`](routes/console.php) at 06:00 and
[RefreshTrendReadOnRaceGoalChanged](app/Listeners/RefreshTrendReadOnRaceGoalChanged.php) all re-bill
only when that digest moved. First connect still uses
[KickoffRecapsJob](app/Jobs/AI/KickoffRecapsJob.php). See [[llm-triggers]] for the re-bill rule.

## This week so far

[WeekComparison](resources/js/components/trends/WeekComparison.tsx) sets this week's km as the figure, with km and
runs against last week through the same weekday ("+4.8 km on last week by thu"). `weekComparison` comes from
`BriefingContext::forUser()`, the same context builder `WeekStateTool` feeds the briefing narrator.

## Load balance

[LoadBalanceCard](resources/js/components/trends/LoadBalanceCard.tsx) is a row that says fresh, steady or heavy and
what that means (`formStatusMeaning`, `resources/js/lib/formStatus.ts`), or how many days of learning are left.
Opened, it shows:

- the signed load balance (long-term minus short-term load);
- a strip of the last 90 days, each day's status (`loadBalanceOf`, mirroring
  [TrainingLoad::formStatus()](app/Services/Run/Metrics/TrainingLoad.php)) bucketed into fresh, steady or heavy
  (`fatigued` and `overreaching` both heavy) and collapsed into runs;
- load, sameness and total cost over the trailing seven dates, each with a one-line gloss naming the athlete's own
  normal range, per the jargon-accessibility rule in [[voice-and-tone]].

`load` is one `TrainingLoad::summary()` call at the 7-day window, minus `weekly_trimp_reference`, which only the
briefing's `BriefingContext` reads. All windows share the controller's app-local `today`. See
[[training-load-metrics]].

## Records

[RecordTiles](resources/js/components/trends/RecordTiles.tsx) shows the 5K, 10K, half and marathon bests, each
opening its record, and "all 11" to `/records` ([[records]]). A distance not set yet says what sets it. The `records`
prop is [PersonalRecord::raceDistanceBests()](app/Models/PersonalRecord.php), which [[profile]] reads too.

## The race

[RaceLine](resources/js/components/trends/RaceLine.tsx) names the active race and how far off it is, and opens
`/race`, where the target, the supported time and the pacing live ([[race-projection]]). With no race it reads
"set a race".

## Supported over time

[SupportedOverTime](resources/js/components/trends/SupportedOverTime.tsx) closes the page as a row: the
supported time at the current race's distance ("58:00 for 10K") and its change since the first point
("3:15 faster since aug 3" in leaf-ink, "slower" in ember-ink). Opened, it draws the season as a stepped line in
leaf with faster up, the target as a dashed ink-3 line labelled "your target m:ss". A step is labelled
"10K · oct 1" only when the effort under it changed. It zooms like the load chart: 1M and 3M chips when the season
is longer, plus "all" (the default), and the same pinch and ctrl + scroll; the row keeps the
whole season, and the y ticks and step labels follow what is in view. Like the record chart it is one
slider: a hover, a drag or the arrow keys pick a day, drawing a dashed cursor with a dot on the line
and a dark tooltip ("dec 9 · 58:45 · 10K, dec 4": the day, its supported time and the effort it
rests on). Escape or a click outside closes it, and a pinch drops it. The points are the daily trend snapshots taken for
the active race from its season's start
([SupportedTimeHistory::for()](app/Services/Run/Plan/SupportedTimeHistory.php), which the trend read's
race tool reads too), which
[TrendSnapshotWriter::writeRange()](app/Services/Run/Trend/TrendSnapshotWriter.php) fills as of each date. With no
race, no supported time, or fewer than two days of history the panel is absent. See
[[supported-time-history-from-daily-trend-snapshots]].

## Removed

The `RangeToggle` (7d/30d/90d/12mo), the badges and the week streak, and the ATL line are gone from
this page. Badges and the streak still render on Profile and run pages; nothing else read them from
Trends. `resources/js/components/dashboard/VitalBars.tsx` and `TrainingLoadCard.tsx` lost their only
caller when the range toggle's `load` section went and were deleted along with it — see
[[dashboard]]'s "Where the deep stats went" for what used to live there.

## Retired trend-read ranges

`AnalysisType::TREND_READ_RANGES` is `['arc']` — `7d` retired 2026-11-09, `30d`/`90d`/`12mo` before it. Their schedule entries
in [routes/console.php](routes/console.php) are gone, and stored rows under a retired discriminator
are hidden by [KnownAnalysisTypeScope](app/Models/Scopes/KnownAnalysisTypeScope.php) the same way a
retired *type* is (see `plan_week_voice`), except keyed on `(analysis_type, discriminator)`
rather than `analysis_type` alone, since `trend_read` itself is still a live case. `UserEraser`'s
`withoutGlobalScope` opt-out still reaches them for account erasure. See [[llm-triggers]] for the
full schedule and [[training-load-metrics]] for the CTL/ATL engine the chart and the narrator's
`TrendRangeTool` both read.
