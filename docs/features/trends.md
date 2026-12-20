---
title: Trends
description: /trends — Temari's read (race day, or six weeks against the six before), then three stacked comparisons (vs last week, vs a month ago, vs race day) and the supported time over the race season
tags: [feature, trends]
status: living
reviewed: 2026-11-09
code_refs:
  - resources/js/pages/Trends.tsx
  - app/Http/Controllers/TrendsController.php
  - resources/js/components/trends/NarrationCard.tsx
  - resources/js/components/trends/WeekComparison.tsx
  - resources/js/components/trends/MonthComparison.tsx
  - resources/js/components/trends/RaceComparison.tsx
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
  - app/Services/AI/AnalysisType.php
  - app/Models/Scopes/KnownAnalysisTypeScope.php
---

# Trends

The page answers one question: **"am I getting fitter, and at what cost?"** Server entry is [TrendsController](app/Http/Controllers/TrendsController.php)
(`__invoke`), rendering the [Trends](resources/js/pages/Trends.tsx) page.

Top to bottom, the page reads as one argument: Temari's read is the only place a verdict is
stated, and everything below it is evidence, in the order a runner would ask for it.

## The verdict

[NarrationCard](resources/js/components/trends/NarrationCard.tsx) renders the `narration` prop — a
single `AnalysisPayload` for the `trend_read` / `arc` row, not a per-range map. A `done` row with a
`title` draws it as the serif headline through [AnalysisStatus](resources/js/components/temari/AnalysisStatus.tsx)
(which also carries flag-wrong and reread) over the story, paragraph breaks and bold kept, capped at
prose width; an untitled row (the rule-based fallback) still splits on its first blank line. The card opts into `AnalysisStatus`'s `collapsible`, so a read taller than four lines fades out behind the `read more` toggle described in [[recaps]] and the charts stay near the top. Any other status (Pending, Queued, Processing, or Failed)
renders the same honest empty card instead: "not written yet" plus the existing per-block "try
again" retry, since every number elsewhere on the page is real and current regardless of whether
the sentence has been written. Direction A deliberately does not distinguish those states further —
see the card's own docblock. The retry button calls [useAnalysisTrigger](resources/js/hooks/useAnalysisTrigger.ts)
directly rather than going through `AnalysisStatus`'s own non-done branches, which by design render
nothing for a plain Pending row.

[TrendReadNarrator](app/Services/AI/Narrators/TrendReadNarrator.php) picks its read from the data
(decision 8 of #2428). With an active race it answers "on track for race day?" from
`get_race_outlook` (weeks left, target against supported time, the supported time's direction this
season), the six closed weeks and plan adherence across the build. With none it reads the last six
closed weeks against the six before, with adherence over them. Either way the model names a
`reading`, a lowercase title and a 200-250 word story in 2-3 paragraphs, stored as
`NarrationContent` JSON. It reads closed weeks only, so it never repeats "vs Last Week" below it.

It re-narrates when a week closes, when late data lands inside a closed week, and on a race change:
[TrendReadFingerprint::forUser()](app/Services/AI/TrendReadFingerprint.php) covers the six weeks
ending last Sunday and adherence over them, plus the active race's id, distance, goal time and
date. A settled post-ingest snapshot repair, [`ai:trend-read arc`](routes/console.php) at 06:00 and
[RefreshTrendReadOnRaceGoalChanged](app/Listeners/RefreshTrendReadOnRaceGoalChanged.php) all re-bill
only when that digest moved. First connect still uses
[KickoffRecapsJob](app/Jobs/AI/KickoffRecapsJob.php). See [[llm-triggers]] for the re-bill rule.

## vs last week

[WeekComparison](resources/js/components/trends/WeekComparison.tsx) is the widest section, since it
carries both halves of the page's question in one card, separated by a rule: km and runs this week
against last week through the same weekday (the gain), then load balance in words, weekly TRIMP, monotony
and strain (the cost). Every number keeps its own label, and every training-load term carries a
one-line plain-language gloss (`formStatusMeaning`, `resources/js/lib/formStatus.ts`) per the
jargon-accessibility rule in [[voice-and-tone]].

`weekComparison` (km/runs) comes from `BriefingContext::forUser()` — the same context builder
`WeekStateTool` feeds the briefing narrator, reused here rather than a new query.
`load` is one [TrainingLoad::summary()](app/Services/Run/Metrics/TrainingLoad.php) call at the
7-day window, not one entry per range, minus `weekly_trimp_reference`, which only the briefing's
`BriefingContext` reads. The comparison labels carry the current Monday-to-today
slice and the prior week's matching weekdays; the load tiles carry their trailing seven calendar
dates. The three cost tiles stay three columns on a phone: each label reserves two lines so the
values share one top whether or not a label wraps, and each tile's line names the window and the
athlete's own normal range without repeating the number above it. The load balance value is labelled with its as-of date. All three windows share the controller's
app-local `today`, and the calendar slice uses the same Sunday-ending week boundaries as
`BriefingContext`. See [[training-load-metrics]].

## Long-term load (vs a month ago)

[MonthComparison](resources/js/components/trends/MonthComparison.tsx) owns the long-term load chart: one
CTL line over the full 365-day `ctlTrend` series (Chart.js, via
[FitnessPanel](resources/js/components/trends/panels/FitnessPanel.tsx)), with the last 30 days before today
shaded and the deload marker kept — no ATL line, no stat tiles on the chart itself, no badge chips.
The shade, the deload dashes and the scrub cursor come from one module-level Chart.js plugin
([fitnessOverlayPlugin](resources/js/components/trends/panels/FitnessPanel.tsx)) that reads
`options.plugins.fitnessOverlay` at draw time, because react-chartjs-2 only reads `plugins` on mount;
a range or ground change reaches it through the memoised `options`, and a scrub writes the cursor
index there and calls `chart.draw()` from `onHover` ([FitnessPanel](resources/js/components/trends/panels/FitnessPanel.tsx)).
The 900 ms first-draw tween is off under `prefers-reduced-motion`; a range change or a zoom redraws
without one (`updateMode="none"`), so a pinch tracks the fingers. The chart zooms as the records chart
does ([[records]]): 1M and 3M chips plus "1Y" for the whole series (default 3M), two fingers on touch,
ctrl or ⌘ + scroll on desktop, all through the shared
[useChartZoom](resources/js/hooks/useChartZoom.ts) and
[ChartRangeChips](resources/js/components/collection/ChartRangeChips.tsx). The headline still reads
the value today, with the change since the window's first day.
The categorical load balance band beneath the line is a plain flex strip, not a second Chart.js
dataset: each day's status (`BAND_BUCKET` in [FitnessPanel](resources/js/components/trends/panels/FitnessPanel.tsx), mirroring
[TrainingLoad::formStatus()](app/Services/Run/Metrics/TrainingLoad.php)) is bucketed into
fresh/steady/heavy (`fatigued` and `overreaching` both heavy) and collapsed into runs.

Long-term load now, a-month-ago and best-this-year are read off that same `ctlTrend` series client-side
([resources/js/lib/trends.ts](resources/js/lib/trends.ts): `ctlNow`, `ctlDaysAgo`, `ctlPeak`) —
no new backend query, so the card and the line can never disagree.

## vs race day

[RaceComparison](resources/js/components/trends/RaceComparison.tsx) follows long-term load: days out, then
"your target" with its time and pace beside "supported by your recent runs", the VDOT race equivalent,
and the one sentence that states the band, all from the same `RacePresenter` as `/race`
([TrendsController::raceOutlook()](app/Http/Controllers/TrendsController.php), [[race-projection]],
[[the-race-page-sets-the-target-beside-supported-time]]). It repeats no long-term load hero: a single
"load balance today" line closes the section. With no race set it is one line and a "set a race" link
to `/race`, with no repeated long-term load.

## Supported over time

[SupportedOverTime](resources/js/components/trends/SupportedOverTime.tsx) follows "vs Race Day": the
supported time at the current race's distance across its season, as a stepped line in leaf with faster
up, the target as a dashed ink-3 line labelled "your target m:ss", and a headline with the change since
the first point ("3:15 faster since aug 3" in leaf-ink, "slower" in ember-ink). A step is labelled
"10K · oct 1" only when the effort under it changed. It zooms like the load chart: 1M and 3M chips when the season
is longer, plus "all" (the default), and the same pinch and ctrl + scroll; the headline keeps the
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
