---
title: Run history (Feed & Calendar)
description: The activity archive — runs by week on the Feed view, a weekly bar-chart grid on the Calendar view, both behind one /history route and both opening on a dark block with one big number.
tags: [feature, runs]
status: living
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/History.tsx
  - resources/js/pages/Activities/Feed.tsx
  - resources/js/pages/Activities/Calendar.tsx
  - app/Http/Controllers/HistoryController.php
  - app/Http/Requests/FeedFilterRequest.php
  - app/Services/Run/FeedQuery.php
  - app/Services/Run/FeedFilters.php
  - resources/js/pages/Activities/weekBuckets.ts
  - resources/js/pages/Activities/useCalendar.ts
  - resources/js/components/history/WeekHero.tsx
  - resources/js/components/history/HistoryNav.tsx
  - resources/js/components/history/RecapCard.tsx
  - resources/js/components/history/RecapStory.tsx
  - resources/js/components/history/WeekSection.tsx
  - resources/js/components/history/WeeklyStatLine.tsx
  - resources/js/components/history/CalendarGrid.tsx
  - resources/js/components/history/DayRunsSheet.tsx
  - resources/js/components/history/EffortLegend.tsx
  - resources/js/pages/Activities/calendarBars.ts
  - app/Actions/Run/BuildCalendarCellsAction.php
  - resources/js/components/history/InlineNote.tsx
---

# Run history (Feed & Calendar)

The run-history area is the user's whole running archive, split into two views
that share a tab strip. Both views are one destination, `/history`
(`HistoryController::index`), not two routes: `?view=calendar` selects the
month grid, any other value (including absent) renders the chronological list.
Each view's props are built independently server-side, so switching never pays
for the other view's queries. [History.tsx](../../resources/js/pages/History.tsx)
is a thin switch between the real [Feed.tsx](../../resources/js/pages/Activities/Feed.tsx)
and [Calendar.tsx](../../resources/js/pages/Activities/Calendar.tsx) page
components based on the `activeView` prop the controller ships.

Each view opens on a dark [EffortHero](../../resources/js/components/temari/EffortHero.tsx) with one
number and no ring: the newest week's km on the Feed, the viewed month's km on the Calendar. Under it sits
[HistoryNav](../../resources/js/components/history/HistoryNav.tsx) — the Feed⇄Calendar switcher (a real
`Link` pill, not client-side state) linking `/history` and `/history?view=calendar`.

**Navigation:** `route('history')` → `/history` (list by default);
`route('history', ['view' => 'calendar'])` → `/history?view=calendar`. Named
route: `history`. The former `/activities` (bare index) and `/calendar` routes
were retired outright, not redirected — `/activities/{activity}` (the run
detail page) is unaffected and still resolves via `RunController::show`.

## System dependencies

- **AI narration** — weekly and monthly recaps come from the [[ai-pipeline]] via `AnalysisType::WeeklyRecap` / `MonthlyRecap`.
- **Recap windowing** — the open week/month is window-gated ([[deferred-recap-windowing]]); recaps are [[chained-narration|chained]].
- **Training metrics** — `WeeklySnapshot` payloads carry CTL/ATL/form from [[training-load-metrics]].
- **Data model** — the shape of `Activity`, `ActivityDetail`, `WeeklySnapshot` is in [[data-model]].

## Feed filters and the journey strip were cut

The mobile-UX port's reconciliation ledger ruled both **cut**, not restyled
(the prototype's own History mockup has no filter popover and no journey-strip
concept): `HistoryFilter.tsx`/`HistoryTabs.tsx`, `useFeedFilters.ts`,
`ActiveFilterChips.tsx`, `ResumeFilterChip.tsx`, `useLastFilter.ts` (orphaned by
the same cut) and `components/activities/JourneyStrip.tsx` are gone, along with
the mood/distance/rarity/sort surface of `FeedFilters.php`/`FeedQuery.php`/
`FeedFilterRequest.php` and `HistoryController::buildJourneyMatch`. The
Calendar's own client-side mood-dim filter rode the same `HistoryFilter`
popover and was cut for the same reason (`useCalendar.ts` no longer exposes
`moodFilter`/`toggleMood`/`resetFilter`/`isFilteredOut`).

**What survived the cut, because it isn't a filter:** the `?week=` deep link
from the weekly-recap Telegram notification (`AnalysisMessagePresenter`) still
pins the Feed to one week — that's server-driven windowing triggered by an
external link, not a user-facing filter control. `FeedFilters`/`FeedQuery` keep
`range`/`rangeAutoWidened`/`rangeStart`/`week` (`rangeStart` only bounds the query and is not sent to the page); the auto-widen-to-reach-the-
newest-run behaviour is unchanged, it's just no longer user-selectable (no
range chip UI).

`groupByWeek`/`WeekBucket`/`RunWithDetail` (real, filter-independent bucketing
logic) moved out of the deleted `useFeedFilters.ts` into their own module,
[weekBuckets.ts](../../resources/js/pages/Activities/weekBuckets.ts).

## Feed — the timeline

[Feed.tsx](../../resources/js/pages/Activities/Feed.tsx) (default export
`RunsIndex`) groups every run **by ISO week** (`groupByWeek` in
[weekBuckets.ts](../../resources/js/pages/Activities/weekBuckets.ts),
Monday-start; undated runs fall into a trailing "no date" bucket). Matching the
prototype's own structure, only the two most recent run-bearing weeks render up
front. "Load older weeks" is a **real page**, not a reveal: it is an Inertia
visit carrying `?weeks=` two higher, and the server ships exactly that many week
sections.

[WeekHero](../../resources/js/components/history/WeekHero.tsx) names the newest of them ("this week", or its
dates when the newest run is older) with its km, runs and load balance. `weekTotals` in weekBuckets.ts reads
a closed week from its snapshot and counts the running week from its runs. Every later
[WeekSection](../../resources/js/components/history/WeekSection.tsx) opens with its dates and totals.
Each section then has the week's [RecapCard](../../resources/js/components/history/RecapCard.tsx), closed
on arrival, and one card of [RunListRow](../../resources/js/components/run/RunListRow.tsx)s.

**The run row is two lines**: a tile in the effort color with the weekday and date, the name and km, then
the place, the effort word and the pace. The place is a pill holding the most local part of
`location_name` (`placeName` in [location.ts](../../resources/js/lib/location.ts)); a long one is cut short
and a run without one says "no place". Below 360px the pace gives its room to the place. Heart rate, time,
mood, the earned card and Temari's line are on the run's own page.

**The recap** row names the week's load balance, plus drift when it is past its alarm (`weekHeadline`).
Behind it, [RecapStory](../../resources/js/components/history/RecapStory.tsx) puts the tappable
[WeeklyStatLine](../../resources/js/components/history/WeeklyStatLine.tsx) (drift and load balance, each
word opening a plain explanation; one past its alarm starts open) above the story. The running week gets
the row only once it has a story or a number past its alarm. The `?week=` deep link opens it on arrival,
since that visitor came to read it.

With no runs at all the hero is Home's
[EmptyRunsState](../../resources/js/components/run/EmptyRunsState.tsx), polling History's own props while a
sync runs. A `?week=` link to a week without runs, from someone who has other runs, says "no runs that
week." instead.

The data comes from `HistoryController`'s list branch in
[HistoryController.php](../../app/Http/Controllers/HistoryController.php). It
returns `runs` and the per-week `weeklySnapshots`. The listing query itself is
not in the controller: [FeedFilterRequest](../../app/Http/Requests/FeedFilterRequest.php)
normalises `range`/`week` off the query string, [FeedQuery](../../app/Services/Run/FeedQuery.php)
resolves them into a [FeedFilters](../../app/Services/Run/FeedFilters.php) DTO
and builds the `Activity` query (always newest-first), and the controller hands
`Inertia::defer()` closures over it — `runs` and
`weeklySnapshots` arrive after the shell paints, in one follow-up request.
The calendar branch defers `cells`, `weeklySnapshots` and `monthlyRecap` the
same way. Both branches send only what the page reads: each run is limited to
`RUN_FIELDS` plus its `detail`, and the weekly snapshots drop their timestamps.
[HistoryController::attachEfforts()](app/Http/Controllers/HistoryController.php)
resolves the page's run efforts in one batch through
[RunEffort::forDetails()](app/Services/Run/Metrics/RunEffort.php) and stamps each
on its run's `detail`, so `RunListRow` never recomputes it per row. The
`stream_summary` column `FeedQuery` selects for that is heavy (about 2.7 KB on
average and 9.9 KB at most per row on seeded demo data) and only needed
server-side, so the controller hides it again once the effort is resolved
instead of shipping it to the client. Two behaviours worth knowing:

- **Auto-widen range** (`FeedQuery::widenRangeToReach`): the window defaults to
  `8w` but the server silently widens it to the smallest preset that reaches the
  user's newest run, escalating to `all`. So the page never makes the user
  hunt for their last run by hand. When it widens, `RangeWidenedNote` explains it.
- **Week paging** (`FeedQuery::weekWindow`): the page floor is the Monday of the
  `?weeks=`-th most recent run-bearing week, and `hasOlderWeeks` says whether a
  run sits behind it. `FeedFilters::WEEKS_PER_PAGE` (2) is both the first paint
  and the step; `MAX_WEEKS` (52) is the ceiling on a hand-edited cursor. Paging
  by *week* rather than by run keeps the unit the same as the one the screen
  renders, so one heavy week cannot consume another week's page. This replaced
  a flat 365-run cap and the truncation note that explained it.

That note, plus the week-deep-link `WeekFocusNote`, is one shape:
[InlineNote](../../resources/js/components/history/InlineNote.tsx), a strip
that names why the list below is not the plain full history.

The **weekly recap** under each week is a `WeeklySnapshot.recap_analysis`
payload rendered through `RecapCard`, with a rule-based fallback
(`weekFallback`) so a week always reads even before the LLM fills it. Only
`is_chain_head` (the latest *completed* week) may regenerate; the in-progress
week (`is_current_week`) waits for the scheduler. See [[recaps]] and
[[ai-pipeline]].

## Calendar — the weekly bar-chart grid

[Calendar.tsx](../../resources/js/pages/Activities/Calendar.tsx) opens on the month's hero: the month
arrows (none past the current month, which a link to a later one also opens), its km, and its runs, days run and longest **consecutive-run-day streak within the visible month**
(`consistencyOf` in [calendarBars.ts](../../resources/js/pages/Activities/calendarBars.ts), derived
client-side from `cells`). Then the monthly recap row, then the grid in one card. The recap row is left out
while the month is still running, and for a closed month with nothing written or under way.

[CalendarGrid.tsx](../../resources/js/components/history/CalendarGrid.tsx)
draws one small bar chart per Mon–Sun week, under a row with the week's dates, km and runs that opens the
weekly recap. A single-run day's bar height is its distance
relative to the month's tallest day (`barHeightPct`/`gridMaxKm` in
calendarBars.ts, with a minimum visible height), its colour is effort. A
day with 2+ runs stacks one segment per run instead (`barSegments` in
calendarBars.ts): bottom-up in the order `cell.runs` arrives — the backend
orders by start time, so the earliest run is at the bottom — each segment
scaled on the same grid-max scale as a single-run bar and coloured by that
run's own effort, with a small gap between segments and each floored at the
same minimum visible height, so a multi-run day is never collapsed to one
hardest-effort colour. Either way the day's summed distance prints above the
bar and the date below it; today's date carries a lime ring. A planned rest
day with no run gets a dashed line instead of a bar; a day with neither a
run nor a plan gets a flat one. **Mood left the
grid** — it now appears only as a word in the multi-run sheet and the run
detail page. The effort key (words, not colour alone) is
[EffortLegend](../../resources/js/components/history/EffortLegend.tsx), a
lazy-loaded bottom sheet opened by the `effort key` button under the grid.

Tap behaviour is per-day: one run links straight to [[run-detail]], 2+ runs
opens [DayRunsSheet](../../resources/js/components/history/DayRunsSheet.tsx)
(a bottom sheet on `resources/js/components/ui/Overlay.tsx`, lazy-loaded via
`tapIsland` so its Base UI Overlay chunk stays off Calendar's first paint)
listing each run's name, distance, pace, effort and mood as a word, each
linking on to its own detail; an empty day is inert. `BuildCalendarCellsAction`
carries a per-day `runs` breakdown (activity id, name, distance, pace, effort,
mood), ordered by start time, so the sheet needs no second query and the bar's
segments stack chronologically — the cell's own `distance_km`/`effort` stay
the already-summed/hardest-of-the-day aggregate, used for the day total label
and the multi-run sheet's header, not for the bar's colour anymore.

Week rows total the **whole** Mon–Sun week, padding days included, because the
row sits beside that week's own ISO-week recap and would otherwise contradict
the sentence next to it. The month also carries a `monthlyRecap`, rendered
through the same `RecapCard` used by the Feed, with no `fallback`: there is no rule-based one for a month.
A week's panel in the grid does show the Feed's `weekFallback` until its recap is written.

**Per-week narration inside the grid** opens from the week's own row and is the same `RecapStory` the Feed
shows, plus a badge for the week's **rarest** earned card, tinted by rarity. A week with no snapshot has no
chevron and nothing to open. The badge lives here and nowhere else on the screen; it is not a day-cell
affordance.

**Month nav** is prev/next `Link`s; there is no swipe, so a horizontal drag
while scrolling never changes the month. They do a **partial reload** (`only: [month, monthLabel,
prevMonth, nextMonth, cells, weeklySnapshots, monthlyRecap]`) so the header
doesn't flash, while still pushing one URL per month so Back works.

## See also

- [[data-model]] — `Activity`, `ActivityDetail`, `WeeklySnapshot` shapes
- [[run-ingest-pipeline]] — how a run becomes a row these pages read
- [[recaps]] — weekly/monthly narrative generation
