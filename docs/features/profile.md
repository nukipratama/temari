---
title: Profile
description: The runner's identity page — lifetime distance ringed by heart rate zones, Temari's profile voice, paces and fitness
tags: [feature, profile]
status: living
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Profile.tsx
  - app/Http/Controllers/ProfileController.php
  - resources/js/components/temari/AnalysisStatus.tsx
  - resources/js/components/profile/ProfileHero.tsx
  - resources/js/components/profile/ProfileVoiceCard.tsx
  - resources/js/components/profile/HeartRateZonesCard.tsx
  - resources/js/components/profile/FitnessEstimateCard.tsx
  - resources/js/components/temari/FaceRing.tsx
  - resources/js/components/profile/PaceTargetsCard.tsx
  - resources/js/components/profile/RecordsRow.tsx
  - resources/js/components/UserAvatarLink.tsx
  - app/Services/Run/Metrics/TimeInZoneSummary.php
  - app/Services/Run/Metrics/VdotEstimator.php
  - app/Enums/PerformanceEvidenceKind.php
  - app/Models/PerformanceEvidence.php
  - app/Models/FitnessAnchor.php
  - app/Actions/Run/Metrics/ResolveHardEffortsAction.php
  - database/migrations/2026_10_01_000100_create_performance_evidence.php
  - database/migrations/2026_10_01_000200_create_fitness_anchors.php
  - routes/web.php
  - app/Actions/Run/Metrics/EstimateThresholdAction.php
  - app/Actions/Run/Metrics/ResolveRecentStreamSummariesAction.php
  - app/Services/Run/Metrics/TrainingPaceCalculator.php
  - app/Services/Run/Plan/WeekSessionTypesBuilder.php
---

# Profile

The Profile page (`/profile`) is the runner's about-me: who they are, how Temari sees them, their lifetime totals, and the paces and zones they train at. Server entry is [ProfileController](app/Http/Controllers/ProfileController.php) (`__invoke`), rendering the [Profile](resources/js/pages/Profile.tsx) page.

**Navigation:** `route('profile')` → `/profile`. Named route: `profile`. There is no bottom-nav "Me" tab — [UserAvatarLink](resources/js/components/UserAvatarLink.tsx) links the avatar in [MobileTopBar](resources/js/components/MobileTopBar.tsx) straight to Profile from every bottom-nav screen but Race. Profile is itself a **pushed screen**: its topbar carries a back chevron to Today and a gear to Settings, and it renders no bottom nav. Profile and Settings stay two separate routes/controllers, not a merged `/me?segment=` route. There is no `/aku` route, and the `/profil` redirect was deleted along with every other legacy redirect. The segmented `MeTabs` nav that used to sit atop both pages was cut, as were the `/accessories` route, controller and page.

## System dependencies

- **AI narration** — `profileVoice` (`ProfileVoice`) is an `Analysis` row from the [[ai-pipeline]]. It is the page's only narrated block.
- **Gamification** — the `PersonalRecord` rows behind the records row come from [[gamification]].
- **Settings** — the Telegram toggles, HR-zone entry, and account deletion moved to the [[settings]] hub; Profile links to it.
- **Data model** — `PersonalRecord` shape in [[data-model]].

## The hero

[ProfileHero](resources/js/components/profile/ProfileHero.tsx) is a dark `EffortHero`, since the page has no single day: the athlete's first name over "running since jun 2026", Temari's face inside one ring, and the all-time distance as the figure, rounded to a whole km, with the number of runs and the longest one (1dp) beside it. Why this shape: [[race-and-profile-lead-with-one-comparison-each]].

The ring ([FaceRing](resources/js/components/temari/FaceRing.tsx)) is split by `timeInZone`, in the zone colors. A part too small to draw keeps a dot, so the numbers live in the zones card below. The ring is dotted while the zones load and for an athlete whose runs carry no heart rate. Before the first run there is no figure, only a sleepy face and a line saying what will fill the page. A revoked Strava connection adds a "reconnect Strava" button.

The numbers come from [LifetimeStats](app/Services/Run/LifetimeStats.php): one aggregate query over `ActivityDetail` (`SUM(distance)`, `MAX(distance)`, `MIN(start_date_local)`) plus a count of the athlete's runs that have a detail row, so a run whose detail never arrived is not counted, converted to km and cached per user for 5 minutes. The totals can therefore trail a just-ingested run by up to the TTL.

## What Temari says about you

[ProfileVoiceCard](resources/js/components/profile/ProfileVoiceCard.tsx) opens on the first sentence of `profileVoice`, with the rest behind "read more", rendered through [AnalysisStatus](resources/js/components/temari/AnalysisStatus.tsx).

This is the merged profile voice: it reads who the runner is from their 12-week mood mix and backs that reading with their lifetime numbers, in one billed call ([ProfileVoiceNarrator](app/Services/AI/Narrators/ProfileVoiceNarrator.php) carries `get_persona_mix` alongside `get_lifetime_stats`, `get_training_paces` and `get_progression_signal`). Server side, `ProfileController::resolveProfileVoice` looks up the `ProfileVoice` analysis keyed by **ISO week** (`isoFormat('GGGG-[W]WW')`) and returns `Analysis::toPayload`. The numbers on the page are live; the prose is refreshed once a week by `ai:weekly-profile` (`invalidate: false`, so the week key is the refresh) or on demand via "Reread". See [[recaps]] and [[ai-pipeline]].

**The evidence it may quote is bounded by the schema, not by the prompt's prose.** The prompt has asked for "one, at most two" numbers since the merge, and live output stacked four of them beside the mood percentages. The fix is [TrendReadNarrator](app/Services/AI/Narrators/TrendReadNarrator.php)'s `reading` move applied here: the response schema carries two required `evidence_*` slots ahead of the paragraph ([ProfileVoiceNarrator](app/Services/AI/Narrators/ProfileVoiceNarrator.php)), the model fills them with the already-formatted figures before it writes a word, and the paragraph may quote nothing but those two — so a third figure has no field to arrive in. The slots are never rendered; only required. **A schema slot is a commitment, not a bound** — live output on 2026-09-10 filled both slots correctly and then quoted a `weekly_streak` figure neither one held, because the prompt carved the streak out as free to mention. The carve-out is gone (the streak is a slot candidate like any other) and the bound is now checked in code: every figure the paragraph quotes is extracted and matched against the two slots plus the mood mix the prompt exempts as *claim* rather than evidence, including the tool's lookback window, its half-window and total run count ([`figureComplaint`](app/Services/AI/Narrators/ProfileVoiceNarrator.php), [QuotedFigures](app/Services/AI/Narrators/QuotedFigures.php)). A leaked figure is handed back to the model once with the offending numbers quoted, and a second leak throws, so the block fails honestly rather than shipping a number the athlete cannot trace ([StructuredChatCaller](app/Services/AI/StructuredChatCaller.php)). The same output printed `1607 seconds` where the Profile's journey card (since cut) printed `26:47` for the same delta, so [ProgressionSignalTool](app/Services/AI/Agent/Tools/ProgressionSignalTool.php) now returns `delta_formatted` beside the raw `delta_sec` and its description makes the formatted one the only quotable form.

## Fitness — VDOT, threshold pace & training paces

[PaceTargetsCard](resources/js/components/profile/PaceTargetsCard.tsx), "your paces", lists the four training paces per km, slowest first: **easy**, **long run** (marathon pace, named by the session that uses it), **tempo**, **interval**, each with a hint of what this week asks of it. [FitnessEstimateCard](resources/js/components/profile/FitnessEstimateCard.tsx) holds **VDOT** and the **threshold** pace further down, as two tiles, or one when only one is known.

**What the hints say.** `ProfileController::fitness` ships `week_sessions` beside the paces — one entry per training day of the current week, `{weekday, session_type, distance_km, is_today}`, built by [WeekSessionTypesBuilder](app/Services/Run/Plan/WeekSessionTypesBuilder.php). It reads the same rows over the same trailing window [CurrentWeekPlanBuilder](app/Services/Run/Plan/CurrentWeekPlanBuilder.php) does and sizes each day through [PlanRenderer::sessionDistanceKm](app/Services/Run/Plan/PlanRenderer.php), the one helper [PlanRenderer](app/Services/Run/Plan/PlanRenderer.php)`::dayPayload` sizes Home's days with, so a distance on this card cannot disagree with the one Home shows for that day. Rest days are dropped: no pace answers to them. The card maps `easy`→easy, `long`→long run, `tempo`→tempo, `interval`→interval, and renders the days that ask for each pace (`mon, sat`, or `wed · 10k` when a single day owns it, `none this week` when none does). With no plan at all each pace falls back to fixed copy — "most of your runs", "long steady efforts", "comfortably hard, 20–40 min", "short hard reps". The pace matching **today's** session type carries a "today" chip; a rest day, a day off-plan, or a `race` day marks none. Which entry is today is decided server-side by `is_today`, against the same `$today` the week itself is built from — the card used to derive it from `new Date()`, so a viewer whose clock sat on the other side of midnight from the server saw the mark on the wrong pace.

**Where the numbers came from** is the line under the title: `per km, from your 5 km record on aug 28`, plus an "old result" chip only when the estimate has nothing recent behind it, plus `tempo and interval from your …` only when the quality anchor diverges from the base one.

`ProfileController::fitness` builds the `fitness` prop from [VdotEstimator](app/Services/Run/Metrics/VdotEstimator.php)`::estimate`, [EstimateThresholdAction](app/Actions/Run/Metrics/EstimateThresholdAction.php)`::__invoke` and [TrainingPaceCalculator](app/Services/Run/Metrics/TrainingPaceCalculator.php)`::fromVdotResult`; `fitness` is `null` (and neither card renders) until a qualifying provisional PR or confirmed performance exists.

These are the same estimators [ProfileVoiceNarrator](app/Services/AI/Narrators/ProfileVoiceNarrator.php) calls via [TrainingPacesTool](app/Services/AI/Agent/Tools/TrainingPacesTool.php) to narrate pace targets in prose — the numbers reach the user both ways, tabulated here and spoken in the voice card above.

### Confirmed performances and the provisional guide

Without confirmed evidence the guide is provisional: [VdotEstimator](app/Services/Run/Metrics/VdotEstimator.php) reads hard efforts the athlete has not confirmed: distance records that cover essentially the whole run ([ResolveHardEffortsAction](app/Actions/Run/Metrics/ResolveHardEffortsAction.php)). Each run's detail stores that record's time in `whole_run_record_sec`, written by [PersonalRecords](app/Services/Run/Metrics/PersonalRecords.php)`::storeWholeRunRecords` at sync and by every record rebuild, because a run's record depends on every earlier run; a request reads only that column and never a split summary. A fast segment inside a longer run never counts, and neither does the Strava workout tag. The [FitnessAnchor](app/Models/FitnessAnchor.php) is captured once, with the first estimate, and only its capture time is read: rises resting on unconfirmed records are replayed from it at up to 1 VDOT a week, while confirmed rises and every drop apply at once. Sustained evidence of at least 3 km is required. The full model is [[supported-race-time-from-recent-efforts]].

A runner-confirmed race or test enters through one validated path, [PerformanceEvidenceRecorder](app/Services/Run/Plan/PerformanceEvidenceRecorder.php). Its two callers are a race outcome confirmed on the Race page ([[a-race-outcome-is-confirmed-not-assumed]]) and a time trial that clears its gate or that the athlete confirms ([[a-time-trial-every-six-weeks]]). It accepts a qualifying distance from 1 km through marathon, elapsed time, performance date, and optional owned activity or race-goal references. Confirmation time is stored separately from performance date, so a later confirmation cannot rewrite what a historical plan knew. Repeating confirmation for the same activity returns its first saved details and does not move that confirmation date. There is no free-standing "log a hard effort" route: the `POST /fitness/evidence` endpoint built for one was removed unbuilt once time trials supplied confirmed efforts.

Confirmed and unconfirmed efforts from the last 16 weeks form one pool, newest per 10% distance band; a confirmed result replaces the same run's unconfirmed record. The supported VDOT is read at the goal race distance (10K without one) from the efforts closest to it. A recent run of at least that distance, or a race-day run of at least half of it, can raise it but never lower it ([[a-race-attempt-cut-short-raises-the-supported-time]]). When the recent confirmed efforts it could rest on differ by at least 10% in VDOT, confidence is `conflicting`. With nothing recent, the newest older effort remains available with `stale` confidence. Confirmed results inside the last three months and at or under 10 km may support threshold and interval paces; the 3 km minimum must still be represented. Controlled quality sessions that were prescribed and successfully completed are counted as corroboration, but never act as a maximal test.

Recording returns `fitness.vdot`, `fitness.vdot_source` (category, date, confidence, stale state, evidence id, evidence kind and distance, corroborating quality count, plus quality source metadata), and the four `training_paces`. The same source and freshness metadata is available on the Profile prop. If a pace changes by at least five seconds per kilometre and planned future sessions exist, the deterministic [Periodizer](app/Services/Run/Plan/Periodizer.php) refreshes those planned rows directly; recording does not request narration. Settled and pinned rows stay fixed, and recommendation revisions/views remain as the history of what was previously shown.

### What counts as a threshold session

[EstimateThresholdAction](app/Actions/Run/Metrics/EstimateThresholdAction.php) reports the median best-sustained pace across the athlete's quality sessions in the trailing 60 days. Two things decide which sessions those are, and both were wrong until measured against a real athlete's 60 days.

**The filter reads Z4+, not Z3+.** Z3 begins near 80% of max HR, which is where a runner with little genuine easy running spends most of an ordinary day. A 30% *Z3+* bar admitted **30 of 38 runs**, including an easy 10 km at 7:31/km that logged 84.3% Z3+. The same 30% bar on *Z4+* admits **8**, and the split is clean: everything accepted ran 6:26/km or faster, everything rejected 6:43/km or slower. `StreamSummary::thresholdZoneShare()` is deliberately separate from `hardZoneShare()`, which has ten other callers and keeps its Z3-inclusive meaning.

**A 20-minute window counts.** The windows are tried longest-first, so a real hour of threshold work still wins where it exists. But quality sessions for this athlete ran **18 to 37 minutes**, and requiring 30 minutes discarded most of them — including a 28-minute 5 km time trial, the single strongest piece of evidence on record. The estimate was then drawn from slower, longer runs.

Together these produced **6:56/km at "high confidence" from 23 samples** for an athlete who had just run 5 km at 5:34/km. The figure is display-only (`ProfileController` is its one consumer, and no prescribed pace reads it), so it never distorted training — but it sits beside VDOT on the Profile, and a wrong number presented confidently is worse than no number.

### Endurance and quality read different evidence

[TrainingPaceCalculator](app/Services/Run/Metrics/TrainingPaceCalculator.php) derives easy and marathon pace from `vdot`, then threshold and interval pace from `quality_vdot`. A deleted or corrected run drops out of the pool and the records [PersonalRecords](app/Services/Run/Metrics/PersonalRecords.php)`::rebuildForUser` rebuilds, so a guide resting on it falls at once.

Quality reads recent short evidence: confirmed results when the athlete has any, distance records otherwise. A shorter confirmed result may keep quality VDOT at or below its sustained companion, but cannot raise it above that sustained evidence. Without a sustained confirmed result there is no confirmed anchor, and without a recent qualifying quality result the quality VDOT equals the endurance VDOT.

Both performance date and confirmation timestamp are checked against a caller-supplied `$asOf`. [TrainingBaseline](app/Services/Run/Plan/TrainingBaseline.php) threads its own date through, so [ComplianceScorer](app/Services/Run/Plan/ComplianceScorer.php) and [SeasonSummaryBuilder](app/Services/Run/Plan/SeasonSummaryBuilder.php) judge old weeks only by evidence and provisional snapshots available then, consistent with [[a-day-is-scored-when-it-is-run]].

## Time in each heart rate zone

[HeartRateZonesCard](resources/js/components/profile/HeartRateZonesCard.tsx) lists all five zones with their share of the last 12 weeks, whole percents, with "<1%" for a share that would round away. They are the numbers behind the hero's ring. The percentages come from [TimeInZoneSummary](app/Services/Run/Metrics/TimeInZoneSummary.php), which sums the per-run `time_in_zone_min` that [StreamAnalysis](app/Services/Run/Ingest/StreamAnalysis.php) already writes onto `activity_details.stream_summary` across the trailing 12 weeks and normalises them. The `timeInZone` and `fitness` props ride one deferred request, so it and [EstimateThresholdAction](app/Actions/Run/Metrics/EstimateThresholdAction.php) read those blobs through the `scoped()` [ResolveRecentStreamSummariesAction](app/Actions/Run/Metrics/ResolveRecentStreamSummariesAction.php): one query and one JSON decode serve both windows. Zone colours and labels are the shared `HR_ZONE_COLORS`/`HR_ZONE_LABELS` in [chartTokens](resources/js/lib/chartTokens.ts), the same pair the [[settings-hr-zones]] editor names its bands with.

When no run in the window recorded heart rate, the card says so and how zones get here. An athlete with no runs at all gets no card. `PersonaMixTool` survives as narration context for the profile voice.

## Records

[RecordsRow](resources/js/components/profile/RecordsRow.tsx) is one row naming the newest of the 5K, 10K, half and marathon records, opening `/records`. The records themselves live on [[trends]] ([[records]]). With none of the four set, the row is not drawn. The `records` prop is one query over `personal_records` ([PersonalRecord::raceDistanceBests()](app/Models/PersonalRecord.php)), not deferred.

`ProgressionSeriesBuilder` stays, because
[ProgressionSignalTool](app/Services/AI/Agent/Tools/ProgressionSignalTool.php) reads its
`progress` figure (the best of the lookback's first four weeks against its last four, as a
`faster` / `slower` / `flat` word) for the profile voice.

## Not on this page

The race and the season are on [[plan-periodizer|Plan]] and [[race-projection|Race]] only, so opening Profile never reads or opens a season. The season goals and their progress are on Plan's season card.

## Settings

Profile carries no settings section of its own; the Telegram notification panel and HR-zone entry live on the [[settings]] hub instead. Settings is reachable from the gear in this screen's topbar ([MobileTopBar](resources/js/components/MobileTopBar.tsx)). Log out moved off the old avatar dropdown (which no longer exists) into a row at the bottom of Settings' Account section.

## Notes / gotchas

- `profileVoice` is keyed **per ISO week**, and `ProfileController` must compute that key the same way `WeeklyProfileCommand` and `DemoRunSeeder` do. `resolveProfileVoice` always returns a payload — `Analysis::toPayload(null, …)` stages a `pending` one when no row matches — and a plain `pending` block renders nothing at all, so a key mismatch shows up as a silently missing voice card rather than an error.
- The voice block leans on the same [AnalysisStatus](resources/js/components/temari/AnalysisStatus.tsx) state machine as the rest of the app — see [[ai-pipeline]] and [[data-model]] (`Analysis`, `PersonalRecord`).
