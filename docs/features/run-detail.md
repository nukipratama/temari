---
title: Run detail (single activity)
description: One run, led by a ring of its kms and four figures, then past you, the splits and the rating, with the rest one tap away
tags: [feature, runs]
status: living
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Runs/Show.tsx
  - app/Http/Controllers/RunController.php
  - resources/js/components/run/RunHero.tsx
  - resources/js/components/run/RunRing.tsx
  - resources/js/components/ui/FoldCard.tsx
  - resources/js/lib/splits.ts
  - resources/js/lib/location.ts
  - resources/js/lib/anchors.ts
  - resources/js/components/run/PrBibStamp.tsx
  - app/Services/Run/Metrics/PrBibResolver.php
  - app/Models/RecordStamp.php
  - app/Http/Controllers/Api/RecordStampController.php
  - resources/js/components/run/EffortScore.tsx
  - resources/js/components/run/PastYouCard.tsx
  - resources/js/components/run/AskAboutRun.tsx
  - resources/js/hooks/useRunQuestions.ts
  - resources/js/components/run/RunLenses.tsx
  - resources/js/components/run/MapWeatherPanel.tsx
  - resources/js/components/run/SameRouteLine.tsx
  - resources/js/components/run/WeatherRail.tsx
  - resources/js/components/run/VitalsCard.tsx
  - resources/js/components/run/SplitsChart.tsx
  - resources/js/components/run/HardMinuteHeatLine.tsx
  - app/Services/Run/Metrics/RunHardMinutes.php
  - app/Services/Run/Plan/PacingReview.php
  - app/Services/Run/Story/SameRouteBuilder.php
  - app/Services/Run/Story/RouteMatchRecorder.php
  - app/Services/Geo/RouteShape.php
  - app/Jobs/Run/MatchRouteJob.php
  - app/Services/Run/Metrics/RunDistanceTimes.php
  - resources/js/components/run/PacingReview.tsx
  - resources/js/components/pacing/PacingReviewStrip.tsx
  - resources/js/components/run/LapsCarousel.tsx
  - resources/js/components/run/RouteMap.tsx
  - resources/js/components/temari/AnalysisStatus.tsx
  - resources/js/components/MobileTopBar.tsx
  - resources/js/lib/nav.ts
  - resources/js/lib/navigationMemory.ts
---

# Run detail (single activity)

`/activities/{activity}` is the deep view of one run. [Show.tsx](../../resources/js/pages/Runs/Show.tsx)
(default export `RunsShow`) renders it from props assembled by
`RunController::show` in [RunController.php](../../app/Http/Controllers/RunController.php),
which 404s on a foreign or not-yet-analyzed activity and lazily kicks a
location-resolve job when the run has GPS but no resolved place name.
`activity` and `detail` are allowlists of the fields the page reads
(`ACTIVITY_FIELDS`, `DETAIL_FIELDS`), not serialized models, so start
coordinates, Strava's raw laps and splits arrays and the other unread columns
never reach the browser; the laps and splits views render from `stream_summary`.

**Navigation:** `route('activities.show', activity)` → `/activities/{activity}`.
Named route: `activities.show`. It is a **pushed** screen: back chevron,
no bottom nav. A visit from a tab or a record page returns to that screen's
recorded internal route and scroll position (`ContextualOrigin` in
[nav](../../resources/js/lib/nav.ts)); a cold deep link, a notification launch or
a visit from any other pushed screen falls back to History.

## Section order

What a reader wants first is in the open; the rest is one row each until tapped
([[the-run-page-leads-with-the-run]]). A slice that adds a section adds it here too:

1. [RunHero](../../resources/js/components/run/RunHero.tsx): name, date and mood, the ring with the place under it, distance, time, pace, heart rate
2. the paused-AI banner, then [RunHydratingNotice](../../resources/js/components/run/RunHydratingNotice.tsx) while the deeper fetch is still in flight
3. [PastYouCard](../../resources/js/components/run/PastYouCard.tsx), when there is a match *(row)*
4. [SplitsChart](../../resources/js/components/run/SplitsChart.tsx)
5. the effort score: [EffortPicker](../../resources/js/components/run/EffortScore.tsx), or one row once saved
6. [LapsCarousel](../../resources/js/components/run/LapsCarousel.tsx), only when the laps say something the splits do not
7. [PacingReview](../../resources/js/components/run/PacingReview.tsx), on a race or aimed time-trial day's run only *(row)*
8. [RunLenses](../../resources/js/components/run/RunLenses.tsx), Temari's read *(row)*
9. vitals and time in zone ([VitalsCard](../../resources/js/components/run/VitalsCard.tsx)) *(row)*
10. [MapWeatherPanel](../../resources/js/components/run/MapWeatherPanel.tsx), map and weather *(row)*
11. [AskAboutRun](../../resources/js/components/run/AskAboutRun.tsx) *(row)*
12. the Strava provenance footer

Each *(row)* is a [FoldCard](../../resources/js/components/ui/FoldCard.tsx), closed on
arrival. The rows a claim can point into are `findable`: their content stays in the
document, hidden, so the browser's find-in-page and
[`revealAnchor()`](../../resources/js/lib/anchors.ts) open the row they land in. The map
and the Q&A panel mount when first opened and stay mounted, so Leaflet and the question thread load on demand.

**While `awaitingDetail` is true** the page renders the hero (with a dotted ring), the
notice, the effort score and the footer only: everything else reads from splits, zones
and effort that have not landed.

## System dependencies

- **AI narration** — the post-run story (headline, body and claims; an old run's separate claims block) and the share image's caption are all `Analysis` rows from the [[ai-pipeline]]; the narrators read Past You through a tool, but the match itself is computed, not narrated. See [[past-you-engine]].
- **Ingestion** — `detail` / `stream_summary` are populated by the [[run-ingest-pipeline]].
- **Geo** — location name is resolved by [[geo-reverse-geocoding]].
- **Weather** — conditions come from [[weather-integration]].
- **Gamification** — the card rarity/badges are assigned by [[gamification]] during ingest.

## Hero: a ring of kms, then four figures

[RunHero](../../resources/js/components/run/RunHero.tsx) fills the shared
[EffortHero](../../resources/js/components/temari/EffortHero.tsx) block with the run's
effort color: the name, the as-recorded date and time with the mood as a word, the ring,
the distance to one decimal with its "km" beside it as the big figure, then time, pace and average heart rate.
The run's place captions the ring, its region on a second line; a run with no place
has no caption. On a phone the name and the share button share the top bar's row with the back chevron
(`.hero-bar-row` in [app.css](../../resources/css/app.css)). A figure the run did not record is left out. Load and climb sit with the vitals, as does
the exact distance.

[RunRing](../../resources/js/components/run/RunRing.tsx) draws one arc per km, a faster km
thicker, around the route's outline. A trailing part-km gets a shorter arc. Past
`MAX_KM_ARCS` (12) the arcs are too short to read, so the ring runs unbroken. The arcs and the fitted
route come from [runRing.ts](../../resources/js/lib/runRing.ts), which the [[share-card]] prints draw from too. A run with no
route shows Temari's face, and one still being fetched a dotted ring. The ring is
decorative; the splits carry the numbers.

**PR bib stamp.** A run that currently holds one of the tracked records (the
5K, 10K, half or full marathon best, or the account's longest run) shows a
race-bib badge such as `10K · PR · 58:41` under the figures, on every view;
when it holds more than one, the rarer record wins.
[PrBibResolver](../../app/Services/Run/Metrics/PrBibResolver.php) builds the
`prBib` prop read-only, with `animate` true while no
[RecordStamp](../../app/Models/RecordStamp.php) row exists for that athlete and
record. Only then does [PrBibStamp](../../resources/js/components/run/PrBibStamp.tsx)
play its punch-in (static under `prefers-reduced-motion`) and a short vibrate
where the browser supports one, then claim the stamp with a fire-and-forget
`POST /api/record-stamps`
([RecordStampController](../../app/Http/Controllers/Api/RecordStampController.php)),
which first checks the athlete holds that record. The claim is keyed on the
record, not the run, so the animation plays once per record per account, on
whichever device opens it first, and a later run that takes the same record
shows the badge statically. Claiming on the POST rather than during the render
keeps the page's GET free of side effects, which its ETag replay
([SetInertiaEtag](../../app/Http/Middleware/SetInertiaEtag.php)) relies on.

The hero also carries the page's one **Share** control, an icon button beside the
name, rendered only when the run has a card; see [[cards-collection]].

## Map and weather

[MapWeatherPanel](../../resources/js/components/run/MapWeatherPanel.tsx) is a row naming
the temperature and place. Opened, it is one sunken slab: the **route map** first, the run's conditions (temperature /
humidity / wind / location) read underneath it. The map is the only heavyweight
child: [RouteMap](../../resources/js/components/run/RouteMap.tsx) is
loaded through `lazyIsland` and decodes `detail.summary_polyline`, so a treadmill run with
no polyline simply omits it and the slab collapses to the conditions row (and
renders nothing at all when the run has neither). The map starts behind a
tap-to-activate overlay button — Leaflet's drag handler otherwise captures a
touch-scroll swipe as a pan gesture, trapping the page mid-scroll on mobile;
one tap dismisses the overlay and enables full drag/zoom, the same pattern
Google Maps embeds use.

The place sits across from the temperature, right-aligned, with the wind below them, so a long
name has room to wrap to three lines before it is cut. With no temperature it takes the row alone.

Under the conditions, [WeatherRail](../../resources/js/components/run/WeatherRail.tsx)
puts the run's air on one °C scale fitted to that run: the average temperature,
feels-like, dew point and, when it rose at least `PEAK_MIN_RISE_C` (2°) above the
average, the peak, with the gap between average and feels-like shaded. Dew point
and peak label above the rail, average and feels-like below, and a label that
would crowd its neighbour moves to the other side, or a row further out when
neither side has room ([`railMarkers()`](../../resources/js/components/run/WeatherRail.tsx)).
A missing reading is just absent, and a run with no reading beside its average
(one sampled before window sampling) draws no rail. Feels-like is Open-Meteo's
Steadman apparent temperature, which runs warmer than the heat index the hot-run
rule uses, so a run can feel like 32° without counting as hot; the rail never
says hot either way (see [[weather-integration]]). Demo runs derive these
readings from their blueprint's temperature, humidity, wind and duration
([RunBlueprint](../../database/seeders/Demo/RunBlueprint.php)).

## Effort score

Any run, of any age and with or without heart rate, can take an effort score. Unscored, an [EffortPicker](../../resources/js/components/run/EffortScore.tsx) sits open under the splits, as a panel on the stat-tile ground: a "Gut check" eyebrow and the voice line "forget the watch. how'd that one feel?" beside a 44px [TemariMascot](../../resources/js/components/temari/TemariMascot.tsx) whose pose follows the slider ([effortPose](../../resources/js/lib/perceivedEffort.ts)), then the score row with save and the 1–10 slider. Saved, it collapses to a "how it felt" row with the score as a chip ("7/10 · very hard" in the band's ink on its tint); a tap reopens the picker, whose "clear" toasts `effort cleared` once the score is gone. The score is read from `detail.perceived_effort` and feeds no load; see [[an-effort-score-is-collected-on-every-run]]. The run's narration reads it, and the first score saved on a narrated run re-narrates the speech once; see [[a-first-effort-score-re-narrates-the-run]].

## You vs past you

[PastYouCard](../../resources/js/components/run/PastYouCard.tsx) is the row
directly under the hero. Closed, it says the pace gap and the run it is measured
against ("10 sec/km faster", "than the same 10.0 km, 30 days ago"), on lime only when
this run was both faster and the better one. Opened, it adds the heart-rate gap, what
the pace gap was worth over the whole distance, the km-by-km duel and a link to the
matched run. `RunController::show` calls a `PastYouMatcher` and passes the `pastYou`
match; `findMatch` deliberately picks the **oldest** qualifying run so the
contrast reads as progress, while the home screen's trend verdict runs off the
same matcher but picks the most *comparable* run instead. Neither pairs runs whose
climb differs by more than 15 m/km or whose planned session types differ, and a
reading either run lacks does not rule the pair out. Both selections, and
the verdict's outcomes, are [[past-you-engine]]. No match means no card at all,
not an empty state.

## Same route

When a run repeats a route, [SameRouteLine](../../resources/js/components/run/SameRouteLine.tsx)
adds one line between the map and the conditions: "8th time on this route", counting
every run there, and "similar runs: fastest 6:32/km · last 6:35/km", each pace linking
to its run. The paces name their scope because a quicker tempo on the same route is
left out of them. It states facts and gives no verdict: Past You stays the page's one
comparison with a better-or-worse reading, and picks by distance and effort wherever
the run was. When the last similar run is also the fastest, only it is named.

**What counts as the same route.** [RouteShape](../../app/Services/Geo/RouteShape.php)
turns `summary_polyline` into the set of 0.0005° grid cells it crosses, filling in
between its points. Two runs share a route when each covers at least 80% of the
other's cells, a cell also matching any of its eight neighbours (roughly 50 to
100 m of GPS drift), and their distances are within 15%. Direction is ignored: a
loop run the other way round is the same ground and the same climb, and a one-way
route run back uphill is still kept out of the comparison by the climb rule below.
Laps of one track match other sessions of about the same distance there. A
polyline of fewer than five cells, a treadmill's scribble, has no route.

**Matched at ingest, never on a page load.** After a run is ingested,
[MatchRouteJob](../../app/Jobs/Run/MatchRouteJob.php) has
[RouteMatchRecorder](../../app/Services/Run/Story/RouteMatchRecorder.php) compare it
with the athlete's other runs of about that distance and store each match in
`route_matches`, once per pair, from the later run to the earlier one. Runs land
out of order, so it pairs in both directions of time, and recording a run again
replaces its pairs. Two uploads of one run overlap in time and are not a repeat.
Both columns cascade off `activities`, so a deleted run leaves the matches with it.

**What is compared.** [SameRouteBuilder](../../app/Services/Run/Story/SameRouteBuilder.php)
counts every visit, then compares only with earlier ones that pass
`PastYouMatcher::isSameKindOfRun()`: pace band, planned session type, temperature
and climb, the same rules Past You uses, without its 21-day gap or 500 m window,
since the last visit is worth seeing however recent it was. With no comparable
visit there is nothing on the page. See [[past-you-engine]].

## What Temari says — headline, story and claims

[RunLenses](../../resources/js/components/run/RunLenses.tsx) is a row whose title is
Temari's own headline, beside a 44px Temari (posed to the run's mood, thinking while the
story is written). Opened, it is **one** narration card, fed from the payloads the
controller resolves from `RunController::RUN_INSIGHT_TYPES`.

**A merged story** is the post-run speech (`AnalysisType::PostRunSpeech`,
[PostRunSpeechNarrator](../../app/Services/AI/Narrators/PostRunSpeechNarrator.php)),
one call that commits to a single reading of the run (`pacing`, `heart_rate`,
`effort_vs_usual`, `plan`, `record`, `conditions` or `week_arc`) and returns
`{title, body, caption, claims}`: a lowercase headline, a 150-220 word body in 2
connected paragraphs, a share caption in temari's voice (no pronoun for the
athlete, sentence case) that is one paragraph of 3-4 full sentences and at most 80 words about the whole run: the session's shape and, on a session of reps, their pace, then whichever of the distance, time and average pace tells the story, leading with what went well and stating a fade as a fact. It holds at most 6 numbers besides an interval session's rep count and rep distance, and never mentions the heart rate, which the card shows on its own. And 0-3 claims that each back the reading with one concrete thing. The
caption prints only on temari's line sticker and goes with a shared link
([[share-card]]), never on this page. Opened, the card renders the whole body, capped at prose width with its paragraph breaks kept, then the claims under a hairline (`AnalysisStatus` `renderDetails`). `RunController` sends the claims beside the `title` and `content`
(body) every narration payload carries. Each claim is `{anchor, text, value?,
delta?}`, with its value and delta as chips and a control that opens the row
holding the reading it names and scrolls to it.

**An old run** keeps the two blocks it was narrated with: the plain speech
("This run's story") and the separate claims row ("What stood out",
`AnalysisType::RunInsight`, a JSON list in `content`). The run insight is no
longer narrated for any run, so its block is hidden as soon as the run's
speech is merged (a headline or claims), and a failed one offers no retry,
since the trigger endpoint refuses that type.

**Falsifiability, not prompt trust.** Every claim's `anchor` names the exact
real thing it describes — `split:<n>` (a 1-indexed km from the run's own
splits), `zone:<z1..z5>` (an HR zone this run actually recorded), or
`metric:<name>` (one of `decoupling` / `hr_drift` / `cadence_drop` /
`pace_variability` / `grade` / `negative_split` / `gap_pace`). Before
persisting, `PostRunSpeechNarrator` checks each claim's anchor against the run's
own `StreamSummary`/`ActivityDetail` and drops any claim that does not
resolve — an LLM cannot narrate a split, zone, or metric the run does not
actually have. A `split:<n>` claim whose `delta` reads `m:ss vs km <k>` is
also dropped unless that gap matches the two splits to the second
(`PostRunSpeechNarrator::checkedSplitDelta()`), because the model did that
subtraction itself and gave one run's km 6 two different gaps to km 4 on two
narrations. A matching gap keeps its claim with the sign set from the splits
(`+` when this km was slower), since the chip shows `delta` verbatim and the
model wrote one slower km as `-`. The day's judged verdict reaches the story
in its context (`day_verdict`), not only through `get_planned_sessions`, which
the model skipped on an easy day judged a hit and nudged it back to easy pace
anyway. Handed that verdict, it nudged again, so on an easy day judged a hit
(`IntentOutcome::EASY_HIT`) a `zone:z3`-or-heavier claim is dropped in code:
the verdict already judged that effort, against the heart-rate cap or, when
the athlete's zones are only estimated, on pace, which leaves a zone share a
weak read anyway. The title, body and caption go through the speech's fact check, which
re-asks once for a pace, distance or share no tool returned, and for a title,
body or caption that calls the run's pacing even ("even pace", "almost perfectly even")
when the full km splits `get_km_splits` returned spread more than 4%
(`SpeechFactCheck::complaint()`); the claims'
figures are left to the anchor check. The same re-ask covers a caption over 80
words or outside 3-4 sentences, one with a sentence that has no verb outside a
`where` or `which` clause ("Hot air and a little late pop at the end."), one
that names the athlete with a pronoun ("I", "my", "me", "you", "your", "they",
"their"), one with more than 6 numbers besides an interval session's rep count and rep distance, one that uses a metric name (TRIMP,
decoupling, VDOT, ACWR, CTL, TSS, VO2max, a zone like Z2 or "zone 4"), or one
that mentions the heart rate ("heart", "HR", "bpm"). On a run where `get_laps`
counts reps, it also covers a caption that never names the rep count, or one
that quotes no pace from the rep laps, as `IntervalDetector::reps()` finds them
among the listed lap rows (`PostRunSpeechNarrator::captionComplaint()`). The
same reps reach the model in the speech's starting context (`reps`: the `count`
and, for `each` rep, its `distance_m`, `duration` and the `paces` of its laps,
from `LapsTool::repLaps()`), because a model that never calls `get_laps` cannot
meet the check; a run with no reps carries no `reps` key. The fact check
accepts a quote of these figures as it does a tool's. A
rewrite rejected again is kept and logged as `narrator.ai.rejected_output_kept`
only when every remaining complaint is caption style (length, sentence count,
a fragment, a pronoun, the number cap, jargon or the heart rate). A fact check,
outcome label or rep check that still fails serves the rule-based speech
([[the-post-run-speech-keeps-its-rewrite]]). The rule-based fallback
([RuleBasedRunInsights](../../app/Services/AI/RuleBased/RuleBasedRunInsights.php))
puts the same claims shape, read from deterministic thresholds, beside the
rule-based speech line, so it never needs the falsifiability check to begin with.

On a race or aimed time-trial day, the speech's context carries the day's `pacing_plan` up front, built by `PlanRenderer::pacingPlanForNarration()` ([PlanRenderer](../../app/Services/Run/Plan/PlanRenderer.php)) from `PostRunSpeechNarrator::context()`, the same method `get_planned_sessions` uses, and the speech reads `get_km_splits` against its `km_paces`, saying plainly whether the run kept the plan's shape and never as a grade. Its paces are tool figures, so the fact check accepts a quote of them.

The card renders through [AnalysisStatus](../../resources/js/components/temari/AnalysisStatus.tsx),
which owns the pending / processing / failed / done states and the "Try again"
retry. The speech is a **chained** analysis: only the chain head (the user's
latest run, `isChainHead` from `Activity::latestIdForUser`) shows the single
**Reread** control, a pill at the foot of the card that regenerates the merged
speech and counts down its cooldown; historical runs are resume-only. On an old
run a half's label (and the hairline above it) is drawn only when its block will
render something, decided by the same `rendersNothing` predicate `AnalysisStatus`
uses: a plain pending block is empty, queued, processing and failed blocks keep
their label, and when nothing renders the whole section is not drawn. See
[[ai-pipeline]] for the narrator/job model behind these rows.

## Ask about this run

[AskAboutRun](../../resources/js/components/run/AskAboutRun.tsx) is
the last row. Opened, it renders the persisted thread **first**,
then the run's own unasked suggestions, then the ask box, so what was already answered reads before the invitation to ask again.

The panel talks to the JSON API directly, not to Inertia props — see
[[run-qa]] for the endpoints and [[scoped-run-qa-not-an-analysis-row]] for why
the rows live outside the `Analysis` model.
[useRunQuestions](../../resources/js/hooks/useRunQuestions.ts) owns the state:
it loads the thread on mount (when the row is opened), polls while any answer is `queued`/`processing`
(a tool-calling answer can block ~90s), gives up after a bounded number of
polls into a "still working" state with a manual re-check rather than spinning
forever, and maps the rate-limit `429`, the paused-generation `409` and a
validation `422` each to their own honest line. A failed question is terminal
by design, so the UI offers to refill the box rather than faking a retry.

A run still in `summary` ingest state says so in the panel: the toolbox behind
the answer drops splits, zones and terrain on that run, so the panel names the
limit up front instead of quietly answering thinner.

## Vitals, splits, laps

[VitalsCard](../../resources/js/components/run/VitalsCard.tsx) sits behind its row with
the time-in-zone bar: average heart rate with the max marked on a 100-190 scale bar, then
a tile for each number the hero leaves out (cadence, steepest grade, flat pace, TRIMP,
climb, exact distance), then decoupling as a marker
on a leaf→citrus→ember gradient with a plain-language line under it. Grade and
flat pace appear only on a run that actually climbed (≥3%), so a flat GPS run
does not show a noisy 0%; a corrupt JSON reading never renders as `NaN`. High
drift is toned as a warning **unless** the run was hot. That verdict is
`ActivityDetail::ranHot()`, sent as the payload's `ran_hot` flag so the
frontend never re-implements it (see [[weather-integration]] for the rule).
Heat explains an upward drift, and cannot explain a negative one. Relative effort is **not** here: it was cut.

[SplitsChart](../../resources/js/components/run/SplitsChart.tsx) reads
`stream_summary.per_km` as a bar chart, taller bar for a faster km, with each km's pace above
its bar, one star on the fastest and a tap-to-read tooltip that dims the other bars. The
paces drop out where the bars get too narrow for them, and past 12 bars the axis counts in
fives. `read more` opens the heart rate on its own strip under the bars (drawn only when at
least two kms recorded one), the color key and the fastest km in words. The trailing sub-km
remainder is appended as a dashed, unranked bar. Bar heights reuse
`computeBarWidth` from [lib/splits.ts](../../resources/js/lib/splits.ts) rather
than a raw min→max stretch, so a run whose kms are seconds apart still reads as
consistent instead of as a dramatic swing.

The chart's header states the hard minutes the run spent ("11.8 hard min"),
from the `hardMinutes` prop that
`RunHardMinutes` in [RunHardMinutes.php](../../app/Services/Run/Metrics/RunHardMinutes.php)
builds with the budget's own easy ceiling (marathon pace, as of the end of the
run's week or today). The week's balance lives on the Plan page's wallet. Each bar is then stacked from
the ground up as easy (leaf), high HR at easy pace (leaf with a stone hatch) and
hard (ember), from the per-km `high_hr_sec_by_gap_pace` histogram that
`StreamAnalysis::highHeartRateByKm` writes onto each `per_km` row. Runs analysed
before that histogram existed keep the plain pace colouring until the owner runs
`run:rebuild-splits`. When at least a minute of high heart rate came at an easy
pace, [HardMinuteHeatLine](../../resources/js/components/run/HardMinuteHeatLine.tsx)
gives the heat context, also under `read more`: the heart-rate-only count ("by HR alone 31.5"), the
run's feels-like and dew point, and the easy ceiling the pace stayed under. See
[[plan-periodizer]] for how the budget counts a hard minute.

A run on a race day or an aimed time-trial day carries a `pacingReview` prop, a lazy closure like `hardMinutes`, that [PacingReview](../../resources/js/components/run/PacingReview.tsx) draws as a "pacing plan vs run" row: the plan's spread and direction over [PacingReviewStrip](../../resources/js/components/pacing/PacingReviewStrip.tsx), one cell per km with the planned split, the split run and the seconds between, leaf where the run was ahead and ember where it was behind. [PacingReview::for()](../../app/Services/Run/Plan/PacingReview.php) picks the plan: a race of the athlete's, in any state, on the run's date, or the date's time trial when it has an aim ([TimeTrial::of()](../../app/Services/Run/Plan/TimeTrial.php); a baseline trial with no aim has no review), whichever the run's distance is within `TimeTrial::DISTANCE_TOLERANCE` (10%) of, the race first. The splits are [PacingStrategy::splits()](../../app/Services/Run/Plan/PacingStrategy.php) at the race's goal time or the trial's aim and the stored `pacing_position`, the default where none is stored ([[race-pacing-ramps-within-three-percent-of-even]]). The run's side is `stream_summary.per_km` plus its trailing partial split, read by [RunDistanceTimes::splitRows()](../../app/Services/Run/Metrics/RunDistanceTimes.php) as the km-splits agent tool reads them, and cut at each planned km's end by interpolating inside the split it falls in. The review is measured from the run's start, so km 1 is the run's first 1000 m; it stops at the last km the run reached the end of and ignores anything past the planned distance. A run that stops within 50 m short of a planned km's end (`PacingReview::BOUNDARY_SLACK_M`, the plan's partial km included) counts as having reached it, its time scaled to the km's full length at the pace run over the metres it covered; a km it spent no time on is left out. A summary-only run, with no splits, has no review. Any other run gets `pacingReview: null` and no section.

[LapsCarousel](../../resources/js/components/run/LapsCarousel.tsx) shows the watch's own
laps as side-scrolling cards, the fastest picked out. A watch that laps every km would
only repeat the splits, so [`lapsMatchSplits()`](../../resources/js/lib/splits.ts) drops
the section when every lap is a km at its split's pace, a short last lap aside; an interval run keeps it.

The page then closes with a static provenance footer — "Synced from Strava",
the sync instant, and the run's own `strava_external_id`.

## Related components, not wired here

Weather and Past You each have a standalone sibling component — `WeatherHero`
and `PastYouStrip` — used by other screens. **This page does not use them**: it
composes its own `MapWeatherPanel` and `PastYouCard`; treat the siblings as
separate widgets, not parts of this page.

## See also

- [[run-ingest-pipeline]] — how `detail` / `stream_summary` get populated
- [[data-model]] — `Activity`, `ActivityDetail`, `Analysis`, `StoryLine`
- [[ai-pipeline]] — the run-detail narration pipeline
- [[cards-collection]] — how the run's card is earned, and the share button that is now the only way to see it
