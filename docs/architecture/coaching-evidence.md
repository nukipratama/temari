---
title: Coaching evidence
description: The one curated reference list behind the app's coaching rules — each source keyed AuthorYear with grade and access, and a rule table mapping each rule to code and its label (evidence-supported, heuristic or product choice)
tags: [architecture, run]
status: living
reviewed: 2026-12-19
code_refs:
  - app/Services/Run/Metrics/TrainingPaceCalculator.php
  - app/Services/Run/Metrics/VdotEstimator.php
  - app/Services/Run/Plan/IntensityPrescriptionResolver.php
  - app/Services/Run/Metrics/Readiness.php
  - app/Services/Run/Metrics/TrainingLoad.php
  - app/Services/Run/Plan/PlanAdapter.php
  - app/Services/Run/Story/BriefingContext.php
  - app/Services/Run/Plan/SegmentGenerator.php
  - app/Services/Run/Plan/TrainingBaseline.php
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Run/Plan/AnchorGrowth.php
  - app/Services/Run/Plan/LongRunCap.php
  - app/Services/Run/Plan/PhaseSchedule.php
  - app/Services/Run/Plan/ComplianceScorer.php
  - app/Services/Run/Plan/PostRaceRecovery.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/RaceAmbitionAssessor.php
  - app/Services/Run/Plan/RaceAmbition.php
  - app/Services/Run/Metrics/RiegelProjector.php
  - app/Services/Gamification/SeasonGamificationContext.php
  - app/Services/Run/Metrics/TrainingFormStatus.php
  - app/Services/Run/Plan/PlanRenderer.php
  - app/Services/Run/Plan/PlanRecalibrationService.php
  - app/Services/Run/Story/Temari.php
  - resources/js/components/settings/HrZonesPanel.tsx
  - app/Services/Run/Metrics/FallOffExponent.php
  - app/Actions/Run/Metrics/ResolveHardEffortsAction.php
  - app/Services/Run/Metrics/FitnessImprovementChecker.php
  - resources/js/lib/raceGoal.ts
  - app/Services/Run/Plan/GoalPaceWork.php
  - app/Services/Run/Plan/TimeTrial.php
  - app/Services/Run/Plan/TimeTrialSchedule.php
  - app/Services/Run/Plan/EasyEffort.php
  - app/Services/Run/Ingest/StreamAnalysis.php
  - app/Models/RunnerProfile.php
  - app/Services/Run/Plan/ReadinessClamp.php
  - app/Services/Run/Plan/SessionIntentJudge.php
  - resources/js/lib/plan.ts
  - resources/js/components/race/SteppingStoneCard.tsx
  - app/Services/Run/Plan/FastFinishLongRun.php
---

# Coaching evidence

ADRs, feature notes and code docblocks cite a source here as `[[coaching-evidence#AuthorYear]]` rather than appealing to "coaching convention". This is a curated list: a source earns a heading only when a rule below relies on it. Each coaching-redesign layer appends its own sources and rule rows.

**Labels.** *Evidence-supported*: a peer-reviewed source backs the rule as applied. *Heuristic*: a defensible model or convention with no peer-reviewed validation for this use; books and non-peer-reviewed conventions (Daniels, Allen & Coggan, Edwards, Banister 1991) never back more than this. *Product choice*: a decision about what the app shows or asks, not a training claim. Rows for the heart-rate cap use three finer labels: *measured*, a peer-reviewed measurement backs the basis of the rule; *convention*, a published method choice, not a tested threshold; *heuristic*, as above, including any number whose size was chosen here on a measured basis. Rows for the stepping stone use *measured* as above, *product definition*, a number the product defines rather than a training claim, and *heuristic*.

**Grade** (strongest design in the source): MA meta-analysis · SR systematic review · RCT · CT controlled trial · COH cohort · XS cross-sectional · LAB laboratory or modelling · CON consensus statement · REV narrative review · NONE no peer review. **Access**: FT full text read · ABS abstract only · NR not read (provenance only).

## Rules

| App rule | Code | Label | Sources |
|---|---|---|---|
| Fitness is a VDOT fitted to race time with Daniels' sustainable-fraction curve; the same model turns a VDOT back into a race time | [VdotEstimator.php](app/Services/Run/Metrics/VdotEstimator.php) | heuristic | [[#DanielsGilbert1979]], [[#OficialCasado2025]] |
| The marathon guide pace is the athlete's marathon race-equivalent pace | [TrainingPaceCalculator.php](app/Services/Run/Metrics/TrainingPaceCalculator.php) | heuristic | [[#DanielsGilbert1979]] |
| Marathon pace is slower than threshold pace | [TrainingPaceCalculator.php](app/Services/Run/Metrics/TrainingPaceCalculator.php) | evidence-supported | [[#SmythMunizPumares2020]], [[#Jones2021]] |
| The threshold guide pace is the pace the athlete could race for an hour | [TrainingPaceCalculator.php](app/Services/Run/Metrics/TrainingPaceCalculator.php) | heuristic | [[#DanielsGilbert1979]], [[#Jones2010]] |
| The interval guide pace is the pace the athlete could race for about eleven minutes | [TrainingPaceCalculator.php](app/Services/Run/Metrics/TrainingPaceCalculator.php) | heuristic | [[#DanielsGilbert1979]] |
| The easy guide pace is the midpoint of the VDOT calculator's E band | [TrainingPaceCalculator.php](app/Services/Run/Metrics/TrainingPaceCalculator.php) | heuristic | [[#DanielsGilbert1979]] |
| An easy step's pace window runs from marathon pace to the slow end of the VDOT calculator's E band | [PaceRange.php](app/Services/Run/Plan/PaceRange.php) | heuristic | [[#DanielsGilbert1979]] |
| A hard step's pace window runs from 5% quicker than target to the grading tolerance slower, matching where a day is graded too hard or off target | [PaceRange.php](app/Services/Run/Plan/PaceRange.php) | product choice | — |
| A continuous threshold block (Peak, 35 minutes) never runs longer than the athlete's own model says they could race at its pace | [IntensityPrescriptionResolver.php](app/Services/Run/Plan/IntensityPrescriptionResolver.php) | evidence-supported | [[#Jones2010]], [[#Jamnick2020]] |
| A CTL/ATL form label never forces rest or a deload and sets no ceiling of its own | [Readiness.php](app/Services/Run/Metrics/Readiness.php) | evidence-supported | [[#Meeusen2013]], [[#Saw2016]] |
| Form is unknown until 42 days of scored history follow the first scored day | [TrainingLoad.php](app/Services/Run/Metrics/TrainingLoad.php) | heuristic | [[#AllenCoggan]], [[#Hellard2006]] |
| The form threshold rises continuously with CTL, so more load never reads fresher | [TrainingLoad.php](app/Services/Run/Metrics/TrainingLoad.php) | heuristic | [[#AllenCoggan]], [[#Vermeire2022]], [[#Imbach2022]] |
| The personal-range guard compares unrounded load against the weeks before the current one, and only when the athlete is ahead of the prescription | [Readiness.php](app/Services/Run/Metrics/Readiness.php), [TrainingLoad.php](app/Services/Run/Metrics/TrainingLoad.php) | evidence-supported | [[#Frandsen2025]], [[#Nakaoka2021]], [[#Impellizzeri2020]] |
| The volume guard compares actual km-to-date with prescribed km-to-date, never with last week | [Readiness.php](app/Services/Run/Metrics/Readiness.php), [BriefingContext.php](app/Services/Run/Story/BriefingContext.php) | evidence-supported | [[#Frandsen2025]], [[#Buist2008]], [[#Soligard2016]] |
| Readiness reads load as unknown while the CTL window still awaits hydration | [BriefingContext.php](app/Services/Run/Story/BriefingContext.php) | product choice | — |
| Monotony and strain describe a week; neither deloads it nor caps readiness | [PlanAdapter.php](app/Services/Run/Plan/PlanAdapter.php), [Readiness.php](app/Services/Run/Metrics/Readiness.php) | evidence-supported | [[#Foster1998]], [[#JonesCM2017]] |
| A return after a gap is handled once, by the missed-week adaptation and the ramp, never as a separate strain deload | [PlanAdapter.php](app/Services/Run/Plan/PlanAdapter.php) | evidence-supported | [[#Frandsen2025]], [[#Impellizzeri2020]] |
| No generated running session exceeds 110% of the longest run in the prior 30 days; with none, the cap is the cold-start long run | [SegmentGenerator.php](app/Services/Run/Plan/SegmentGenerator.php), [TrainingBaseline.php](app/Services/Run/Plan/TrainingBaseline.php) | evidence-supported | [[#Frandsen2025]] |
| No share of the week caps the long run: the race band, 150 minutes and the 110% cap do, and the other days of a race block are sized from a long run still held to half the week | [TrainingBaseline.php](app/Services/Run/Plan/TrainingBaseline.php), [LongRunCap.php](app/Services/Run/Plan/LongRunCap.php) | evidence-supported (no share cap), heuristic (how the other days are sized) | [[#Frandsen2025]], [[#Fokkema2020]] |
| The Race page says the longest run falls short when it stays under 90% of the race, or of the longest run the plan ever asks for | [LongRunReach.php](app/Services/Run/Plan/LongRunReach.php) | product choice (the 90%), evidence-supported (half-marathon runners' longest run averaged about 91% of the race) | [[#Fokkema2020]] |
| A recovery week's long run reaches at most 65% of the 110% single-run cap and a taper week's at most 80%, never under the long run's own floor | [PhaseSchedule::longRunCapShare()](app/Services/Run/Plan/PhaseSchedule.php), [SegmentGenerator.php](app/Services/Run/Plan/SegmentGenerator.php) | evidence-supported (a taper cuts volume), heuristic (the two shares) | [[#Bosquet2007]], [[#Frandsen2025]] |
| A Tempo or Interval day is long enough for its warmup, hard work and recoveries, under the 110% single-run cap; a session that can't fit shortens to ten hard minutes or two reps before the day turns Easy | [SegmentGenerator::sessionKm()](app/Services/Run/Plan/SegmentGenerator.php), [Periodizer.php](app/Services/Run/Plan/Periodizer.php) | evidence-supported (the cap), heuristic (the ten-minute minimum) | [[#Frandsen2025]], [[#Tjonna2013]], [[#GunnarssonBangsbo2012]], [[#Gliemann2015]] |
| An easy day runs at least 30 minutes at the athlete's easy pace, deload and taper included, and only the 110% single-run cap may cut it | [SegmentGenerator.php](app/Services/Run/Plan/SegmentGenerator.php), [TrainingBaseline.php](app/Services/Run/Plan/TrainingBaseline.php) | heuristic | [[#Daniels2014]], [[#Bosquet2007]], [[#Frandsen2025]] |
| A week's easy days share its easy volume evenly rather than graded off the long run | [SegmentGenerator.php](app/Services/Run/Plan/SegmentGenerator.php) | heuristic | [[#HigdonNovice5K]], [[#HansonsMarathonMethod]] |
| The long run is at least 1.25&times; the easy floor | [SegmentGenerator.php](app/Services/Run/Plan/SegmentGenerator.php) | heuristic | none |
| A return from a break steps the weekly anchor back to the established level, from a start the break's length picks, climbing only after a followed week | [SeasonService.php](app/Services/Run/Plan/SeasonService.php), [TrainingBaseline.php](app/Services/Run/Plan/TrainingBaseline.php) | heuristic | [[#Daniels2014]], [[#Daniels2022]] |
| During a return only its steps raise the anchor, never the trailing mean of the weeks the plan asked for, and it ends after its last step | [SeasonService::rampBackFromBreak()](app/Services/Run/Plan/SeasonService.php) | heuristic | [[#Daniels2014]], [[#Daniels2022]], [[#Bertelsen2017]], [[#MujikaPadilla2000b]] |
| A return's steps and its end move the week with no week-to-week cap; the 110% single-run cap bounds each run in it | [SeasonService::rampBackFromBreak()](app/Services/Run/Plan/SeasonService.php), [TrainingBaseline::progressionCapKm()](app/Services/Run/Plan/TrainingBaseline.php) | evidence-supported (the session cap), heuristic (no week-to-week cap, where the evidence is mixed; the steps) | [[#Frandsen2025]], [[#Buist2008]], [[#Damsted2019]], [[#Nielsen2014]], [[#Daniels2014]], [[#Daniels2022]] |
| The established level counts only a six-week window that at least three of its weeks ran at 75% of, so one or two outlier weeks never set it | [TrainingBaseline::establishedLevelKm()](app/Services/Run/Plan/TrainingBaseline.php) | heuristic | [[#Daniels2022]], [[#Gabbett2016]] |
| During a return from a break, a race season's volume floor is the trailing mean, never above the return's anchor, so neither the weeks before the break nor the plan's own weeks hold the block above the return steps | [SeasonService.php](app/Services/Run/Plan/SeasonService.php) | heuristic | [[#Daniels2014]], [[#Daniels2022]] |
| A race block holding its increases averages its training weeks at the volume floor, each within 10% of it | [TrainingBaseline.php](app/Services/Run/Plan/TrainingBaseline.php) | heuristic | [[#Gabbett2016]], [[#Impellizzeri2020]] |
| A goal-less season's four-week cycle averages its frozen anchor, unless a long-run cap binds | [TrainingBaseline.php](app/Services/Run/Plan/TrainingBaseline.php) | heuristic | [[#Doherty2020]], [[#Coyle1984]], [[#MujikaPadilla2000a]] |
| Three steady weeks, each at 90% or more of the plan with its easy running under the cap, raise the season's anchor to the level held, and the next training week asks for at most 20% more than the middle week | [AnchorGrowth.php](app/Services/Run/Plan/AnchorGrowth.php) | heuristic | [[#Frandsen2025]], [[#Damsted2019]], [[#Nielsen2014]], [[#Buist2008]], [[#Daniels2022]] |
| Following the prescription never lowers the anchor; only running well short of it re-anchors mid-season or at rollover | [SeasonService.php](app/Services/Run/Plan/SeasonService.php) | heuristic | [[#Coyle1984]], [[#MujikaPadilla2000a]], [[#MujikaPadilla2000b]] |
| The Build ramp is a heuristic, not a safety rule | [PhaseSchedule.php](app/Services/Run/Plan/PhaseSchedule.php) | heuristic | [[#Buist2008]] |
| Every race up to 25 km tapers for two weeks, cutting volume to 0.6× and then 0.4× of the build level | [PhaseSchedule::taperWeeksForDistance()](app/Services/Run/Plan/PhaseSchedule.php) | evidence-supported | [[#Bosquet2007]], [[#Wang2023]] |
| A race moved later after its taper has run never tapers longer than three weeks in one stretch: the current week rebuilds at the build level, and the resume ceiling reads the weeks before the taper | [Periodizer::sliceFromCurrentWeek()](app/Services/Run/Plan/Periodizer.php), [PlanInputsGatherer.php](app/Services/Run/Plan/PlanInputsGatherer.php) | evidence-supported (tapers of 21 days or less help), heuristic (one rebuild week, the re-taper itself) | [[#Wang2023]], [[#Bosquet2007]], [[#MujikaPadilla2000a]], [[#ThomasMujikaBusso2009]], [[#PyneMujikaReilly2009]] |
| An athlete may bring back a dropped quality session outside race week for a race up to 10 km, and outside race week and the 2 weeks before it for anything longer | [PreRaceWindow::locksOverride()](app/Services/Run/Plan/PreRaceWindow.php) | evidence-supported (intensity kept in the taper), heuristic (the 10 km cut-off) | [[#Bosquet2007]], [[#Wang2023]], [[#Mujika2010]] |
| Every fourth week of Base, Build and Peak is a recovery week, Taper is exempt, and a slot on the last week before Taper or the first Peak week moves earlier, or is dropped when that puts it within two weeks of the previous one | [PhaseSchedule::withScheduledDeloads()](app/Services/Run/Plan/PhaseSchedule.php) | heuristic | [[#Kiely2018]] |
| Steady-segment decoupling describes a run; only easy-effort days run past the heart-rate cap count a week as run too hard | [PlanAdapter.php](app/Services/Run/Plan/PlanAdapter.php) | evidence-supported | [[#Smyth2022]], [[#CoyleGonzalezAlonso2001]], [[#Maunder2021]], [[#Racinais2015]] |
| An athlete with zones from Strava, a manual edit or an observed peak runs Easy and Long days under the top of zone 2 (the `Z3` lower bound), with pace as a hint; config-default zones keep pace the target. The cap estimates the first ventilatory threshold, and fixed-percentage zones place individuals in different domains (coaching-evidence-base claim 24: Jamnick 2020, Mann 2013, Seiler 2010), an error likely larger than any choice below | [RunnerProfile.php](app/Models/RunnerProfile.php), [PlanRenderer.php](app/Services/Run/Plan/PlanRenderer.php) | heuristic | [[#Jamnick2020]] |
| An easy-effort day (Easy, or Long with no marathon-pace block) is too hard past 15 minutes over the cap, or 20% of moving time when its runs total under 75 minutes | [EasyEffort.php](app/Services/Run/Plan/EasyEffort.php), [SessionIntentJudge.php](app/Services/Run/Plan/SessionIntentJudge.php) | convention | [[#Sylta2014]] |
| A quality day is `hit` only when its evidence covers about 90% of the requested work (every tempo block together, or the reps needed); a pace window at pace that covers less needs heart rate at or above the work zone over the requested minutes, and is otherwise `unknown` | [SessionIntentJudge::interval()](app/Services/Run/Plan/SessionIntentJudge.php), [SessionIntentJudge::tempo()](app/Services/Run/Plan/SessionIntentJudge.php) | heuristic | [[#Soligard2016]], [[#Impellizzeri2020]], [[#SeilerKjerland2006]] |
| A session's goal is read from its time in zone, which gives no per-session limit of its own | [EasyEffort.php](app/Services/Run/Plan/EasyEffort.php) | measured | [[#SeilerKjerland2006]] |
| The first 5 minutes of a run are not read against the cap | [StreamAnalysis.php](app/Services/Run/Ingest/StreamAnalysis.php) | heuristic (measured basis) | [[#Hunt2015]], [[#VanOost2025]] |
| Time over the cap counts only where the 30-second rolling-average heart rate sits more than 5 bpm above it | [StreamAnalysis.php](app/Services/Run/Ingest/StreamAnalysis.php) | heuristic (measured basis) | [[#Zhang2020]], [[#Wang2017]], [[#Pasadyn2019]], [[#Gillinov2017]] |
| A long run's hint says the pace may slow late: heart rate drifts up over a long effort, more in heat | [plan.ts](resources/js/lib/plan.ts) | measured | [[#CoyleGonzalezAlonso2001]], [[#Lafrenz2008]], [[#Wingo2005]] |
| One easy-effort day speaks for the week past double the ragged line: 30 minutes, or 40% of a run under 75 minutes | [EasyEffort.php](app/Services/Run/Plan/EasyEffort.php), [PlanAdapter.php](app/Services/Run/Plan/PlanAdapter.php) | heuristic | — |
| At a ModerateOk ceiling a quality session keeps its type with 75% of its hard minutes, and a time trial is eased to an easy run | [ReadinessClamp.php](app/Services/Run/Plan/ReadinessClamp.php) | heuristic | — |
| Deleting a run re-grades its day from the surviving runs in either direction; an excused day keeps its verdict | [ComplianceScorer.php](app/Services/Run/Plan/ComplianceScorer.php) | product choice | — |
| After a marathon-class race (30 km or more run), 14 days carry no quality and the first full week after race day runs at the deload multiplier | [PostRaceRecovery.php](app/Services/Run/Plan/PostRaceRecovery.php), [PlanInputsGatherer.php](app/Services/Run/Plan/PlanInputsGatherer.php), [Periodizer.php](app/Services/Run/Plan/Periodizer.php) | evidence-supported | [[#Sherman1984]], [[#Warhol1985]], [[#MartinezNavarro2021]] |
| After a race of over 15 km, 7 days carry no quality; after 15 km or less, 3 days; the 30 km and 15 km class thresholds are conventions (the research found no half-marathon or shorter recovery timelines) | [PostRaceRecovery.php](app/Services/Run/Plan/PostRaceRecovery.php) | heuristic | — |
| The supported VDOT is read at the race distance (the goal race, or 10K) from whole-run hard efforts of the last 16 weeks, newest per ±10% band; nothing in 16 weeks falls back to the newest older effort, labelled stale | [VdotEstimator.php](app/Services/Run/Metrics/VdotEstimator.php) | evidence-supported (window), heuristic (fallback) | [[#SmythMunizPumares2020]], [[#EmigPeltonen2020]], [[#Coyle1984]] |
| An unconfirmed hard effort is a distance record covering essentially the whole run; embedded segments, the Strava workout tag and heart rate never qualify a run | [ResolveHardEffortsAction.php](app/Actions/Run/Metrics/ResolveHardEffortsAction.php) | heuristic | [[#MolinaGarcia2022]] |
| Efforts bracketing the race distance are log-interpolated, otherwise the closest sets it; each projection is the slower of the VDOT equivalence and a power law with the athlete's fall-off | [VdotEstimator.php](app/Services/Run/Metrics/VdotEstimator.php) | evidence-supported | [[#EmigPeltonen2020]], [[#BlytheKiraly2016]], [[#VickersVertosick2016]], [[#Riegel1981]] |
| The personal fall-off k is fitted within an 8-week cluster spanning at least 1.5× in distance, clamped to [1.06, 1.15], defaulting to 1.08 up to 10K, 1.10 to the half and 1.15 beyond | [FallOffExponent.php](app/Services/Run/Metrics/FallOffExponent.php) | heuristic | [[#BlytheKiraly2016]], [[#VickersVertosick2016]], [[#Riegel1981]] |
| A recent training run of at least the race distance floors the supported time; it never sets one alone, and heart rate never becomes a time | [VdotEstimator.php](app/Services/Run/Metrics/VdotEstimator.php) | evidence-supported | [[#SmythMunizPumares2020]], [[#Hunter2023]], [[#MolinaGarcia2022]] |
| A run on a scheduled race day that covers at least half the race distance floors the supported time too, at the slower of the VDOT equivalence and the athlete's own fall-off; it never lowers it, and a rise from it is capped | [VdotEstimator.php](app/Services/Run/Metrics/VdotEstimator.php) | evidence-supported (projection), heuristic (half the distance, floor only) | [[#Riegel1981]], [[#EmigPeltonen2020]], [[#VickersVertosick2016]] |
| A rise resting on unconfirmed records lifts the supported VDOT by at most 1.0 a week from the anchor's capture; confirmed rises and drops apply at once | [VdotEstimator.php](app/Services/Run/Metrics/VdotEstimator.php) | heuristic | — |
| An improvement of at least 0.5 VDOT is noted at most once a week; the Race page and Trends' supported-time chart name the effort behind the supported time, and never ask the athlete to vouch for a run | [FitnessImprovementChecker.php](app/Services/Run/Metrics/FitnessImprovementChecker.php), [raceGoal.ts](resources/js/lib/raceGoal.ts) | product choice | — |
| A target backed by evidence covering under half the race distance is `low_evidence`, and the prescribed race time is the slower of target and supported | [RaceAmbitionAssessor.php](app/Services/Run/Plan/RaceAmbitionAssessor.php), [RaceAmbition.php](app/Services/Run/Plan/RaceAmbition.php) | evidence-supported | [[#VickersVertosick2016]], [[#Keogh2019]], [[#OficialCasado2025]], [[#BlytheKiraly2016]], [[#Riegel1981]] |
| The 3% and 6% ambition bands against supported race time | [RaceAmbitionAssessor.php](app/Services/Run/Plan/RaceAmbitionAssessor.php) | heuristic | — |
| A Riegel projection slower than the goal adds no quality session; the projection is display only, with its fitted exponent floored at 1.0 and efforts under 3.5 min excluded | [PlanAdapter.php](app/Services/Run/Plan/PlanAdapter.php), [RiegelProjector.php](app/Services/Run/Metrics/RiegelProjector.php) | evidence-supported | [[#Riegel1981]], [[#BlytheKiraly2016]], [[#VickersVertosick2016]] |
| In the last 6 weeks before a race up to 10K and the last 8 before a longer road race, Build, Peak and Taper weeks of an on-track or ambitious goal, or of an unsupported one at its stepping-stone pace, turn one quality session into goal-pace work; a scheduled deload keeps its deload session | [GoalPaceWork.php](app/Services/Run/Plan/GoalPaceWork.php) | heuristic | [[#PfitzingerDouglas2019]], [[#PfitzingerLatter2015]], [[#Daniels2022]], [[#Kiely2018]] |
| A run's hard minute is one with heart rate in zone 3 or above at a grade-adjusted pace faster than marathon pace, the easy ceiling the easy-run grade uses; heart rate alone decides a run with no pace stream or an athlete with no training paces. The weekly hard-minute ceiling reads this one figure, and the plan's demanding-day check flags 10 or more of these minutes; readiness's sustained-threshold reason stays on heart rate alone (zone 4 or above for 10 minutes), since heat strain is recovery stress at any pace, and the plan's demanding-day check counts that reason too | [StreamSummary::hardMinutes()](app/Services/Run/Metrics/StreamSummary.php), [RecentTrainingStress.php](app/Services/Run/Metrics/RecentTrainingStress.php), [PlanInputsGatherer.php](app/Services/Run/Plan/PlanInputsGatherer.php) | heuristic (the zone-3 floor stands in for the first threshold; the pace gate is chosen) | [[#Seiler2010]], [[#CoyleGonzalezAlonso2001]] |
| With a VDOT, generated quality gives way until a week's hard minutes, planned and already run, stay at or under 30% of its minutes, so at least 70% of training time is easy; a race or time trial never gives way. The current week's 30% is fixed at its first regeneration, so the cap the athlete sees holds while spending and booking move | [Periodizer::hardCeiling()](app/Services/Run/Plan/Periodizer.php) | heuristic (a ceiling, not a target: no source fixes 30%; it sits between the ~20% hard share that improved more and the ~33% that improved less in [[#EsteveLanao2007]], and is looser than the ≥80% easy share world-class runners log) | [[#EsteveLanao2007]], [[#Haugen2022]], [[#SeilerKjerland2006]] |
| Goal-pace work replaces the week's Interval for a 5K or 10K and its Tempo for the half or marathon (else its first Tempo or Interval), never adds a hard day, and stays under the hard-day budget, hard-minute ceiling and readiness clamp | [GoalPaceWork.php](app/Services/Run/Plan/GoalPaceWork.php), [Periodizer.php](app/Services/Run/Plan/Periodizer.php) | product choice | — |
| Goal-pace minutes by kind and phase (5K 15/20/10, 10K 21/24/12, half 30/40/20 in Build/Peak/Taper; the marathon keeps 25/35/20), the same for every band that gets goal-pace work | [IntensityPrescriptionResolver.php](app/Services/Run/Plan/IntensityPrescriptionResolver.php) | heuristic | [[#PfitzingerDouglas2019]], [[#PfitzingerLatter2015]], [[#Daniels2022]] |
| Peak's first race-specific session (goal pace, or the marathon's race Tempo) is never below the last Build quality session's hard minutes, capped at the phase target; a too-hard verdict still steps it down | [IntensityPrescriptionResolver::resolve()](app/Services/Run/Plan/IntensityPrescriptionResolver.php), [Periodizer.php](app/Services/Run/Plan/Periodizer.php) | heuristic | [[#Haugen2022]], [[#Casado2022]], [[#Daniels2022]], [[#ArcelliCanova1999]] |
| Taper goal-pace work keeps the last Peak session's pace and rep length at about half its hard minutes, in whole work units and at least the minimum structure | [IntensityPrescriptionResolver.php](app/Services/Run/Plan/IntensityPrescriptionResolver.php), [GoalPaceWork.php](app/Services/Run/Plan/GoalPaceWork.php) | evidence-supported (intensity kept, volume cut 41–60%), heuristic (the exact half) | [[#Bosquet2007]], [[#Wang2023]], [[#Mujika2010]] |
| Quality progression never reads a Taper session, and a too-hard verdict steps a dose down to two reps or ten minutes at least | [PlanInputsGatherer.php](app/Services/Run/Plan/PlanInputsGatherer.php), [IntensityPrescriptionResolver.php](app/Services/Run/Plan/IntensityPrescriptionResolver.php) | evidence-supported (a taper's cut is deliberate), heuristic (the minimum) | [[#Bosquet2007]], [[#Wang2023]], [[#MujikaPadilla2000a]] |
| An ambitious goal's goal-pace work runs at the stepping-stone pace and closes at the real goal pace: the final rep of four or more, otherwise the last quarter of each block or of the last rep, and grading judges each rep or block against its own pace | [GoalPaceWork.php](app/Services/Run/Plan/GoalPaceWork.php), [SegmentGenerator.php](app/Services/Run/Plan/SegmentGenerator.php), [SessionIntentJudge.php](app/Services/Run/Plan/SessionIntentJudge.php) | heuristic | [[#Daniels2022]], [[#KylloLanders1995]] |
| On-track goals rehearse the real goal pace; low-evidence and unknown goals get none, and the marathon keeps its supported-pace race Tempo and race Long for them. Recreational marathoners race at about 85% of critical speed, so a goal pace near the supported one is a sustainable rehearsal stimulus | [IntensityPrescriptionResolver.php](app/Services/Run/Plan/IntensityPrescriptionResolver.php), [GoalPaceWork.php](app/Services/Run/Plan/GoalPaceWork.php) | heuristic | [[#SmythMunizPumares2020]], [[#PfitzingerDouglas2019]] |
| An unsupported goal is given a nearer, moderately hard stepping stone beside it rather than being rewritten: the target stays as stated and the stepping stone moves with the supported time; low-evidence and unknown goals get none | [RaceAmbitionAssessor.php](app/Services/Run/Plan/RaceAmbitionAssessor.php), [SteppingStoneCard.tsx](resources/js/components/race/SteppingStoneCard.tsx) | measured | [[#KylloLanders1995]], [[#BanduraSchunk1981]] (mechanism only) |
| The stepping stone is the supported time × 0.97, rounded to whole seconds: the on-track edge, not a research number | [RaceAmbitionAssessor.php](app/Services/Run/Plan/RaceAmbitionAssessor.php) | product definition | — |
| For a goal of an hour or less, stepping-stone work runs at the stepping-stone or threshold pace, whichever is faster, never faster than goal pace | [RaceAmbitionAssessor.php](app/Services/Run/Plan/RaceAmbitionAssessor.php) | heuristic | [[#Daniels2014]] |
| An unsupported 5K to half goal's goal-pace work runs at the stepping-stone pace with the full on-track dose, and an unsupported marathon's race Tempo and race long run there with the existing minutes, because the stepping-stone pace equals the on-track edge | [GoalPaceWork.php](app/Services/Run/Plan/GoalPaceWork.php) | heuristic | [[#PfitzingerDouglas2019]], [[#PfitzingerLatter2015]], [[#Daniels2022]] |
| From mid-Build through Peak, at least two weeks apart, a 5K-to-half goal's long run ends with its last fifth at race-specific pace (a 5K goal's at its supported 10K pace outside goal-pace weeks); it is a hard day that yields to Tempo and Interval days, never falls in a recovery or taper week and never on a long run longer than any run so far | [FastFinishLongRun.php](app/Services/Run/Plan/FastFinishLongRun.php), [Periodizer.php](app/Services/Run/Plan/Periodizer.php) | heuristic (no trial compares long-run content) | [[#PfitzingerLatter2015]], [[#PfitzingerDouglas2019]], [[#Haugen2022]], [[#Fokkema2020]], [[#Frandsen2025]] |
| A time trial is 5K, or 10K for a half marathon or longer goal once the 110% single-run cap reaches 10 km ([[a-10k-trial-waits-until-the-single-run-cap-holds-it]]), and always 5K with no supported time or no quality slot; it falls 4 weeks before race week, then every 6 weeks earlier, never in the last 2 weeks before race week (a moved trial or a retry may fall 3 weeks out, [[a-moved-time-trial-may-land-three-weeks-out]]), and a season with no race starts in its third week, then every 6 weeks; a season with no supported time or no quality slot opens with a baseline trial in its second week, the cadence following it with no trial in the 4 weeks after it ([[a-season-with-no-supported-time-gets-a-baseline-trial]]); a trial due in a scheduled Deload week falls due the week before it | [TimeTrial.php](app/Services/Run/Plan/TimeTrial.php), [TimeTrialSchedule.php](app/Services/Run/Plan/TimeTrialSchedule.php) | heuristic (the schedule), evidence-supported (the 10K waiting for the cap) | [[#Kiely2018]], [[#Machado2015]], [[#Laursen2007]], [[#HurstBoard2017]], [[#Frandsen2025]], [[#HigdonNoviceHalf]], [[#VickersVertosick2016]] |
| A 5K trial aims at the time the quality VDOT gives, the fitness behind threshold and interval paces; a 10K aims at the supported time | [PlanInputsGatherer.php](app/Services/Run/Plan/PlanInputsGatherer.php) | heuristic | [[#EmigPeltonen2020]] |
| Confirmed evidence or a hard effort within ±10% of the trial distance, dated from 4 weeks before a trial's due week, skips that trial | [TimeTrialSchedule.php](app/Services/Run/Plan/TimeTrialSchedule.php) | heuristic | — |
| A time trial replaces the week's first quality session and never adds a hard day; a week with no quality slot puts it on its first easy run at least two days from every long run and hard day, or else in place of the long run; either way it adds the week's one hard day ([[a-season-with-no-supported-time-gets-a-baseline-trial]]); a skipped trial is offered once more the following week, and a skipped retry or a trial answered "no" is not | [Periodizer.php](app/Services/Run/Plan/Periodizer.php), [TimeTrialSchedule.php](app/Services/Run/Plan/TimeTrialSchedule.php) | product choice | — |
| A run on the trial day becomes confirmed evidence when it is within ±10% of the trial distance and no slower than the aim plus 5%, or averages heart-rate zone 4 or above; a trial with no supported time has only the heart-rate test, then the ask ([[a-season-with-no-supported-time-gets-a-baseline-trial]]); heart rate only gates effort and never becomes a time | [TimeTrial.php](app/Services/Run/Plan/TimeTrial.php) | heuristic | [[#MolinaGarcia2022]], [[#EsteveLanao2008]] |
| On a planned trial day only, a run longer than the ±10% band is read by its best split at the trial distance, with the split's heart rate or else the run's; confirmed evidence is that split at the trial distance, never the whole run. A shorter run, or one with no split at the trial distance, is read whole. Every other evidence stays whole-run | [TimeTrial.php](app/Services/Run/Plan/TimeTrial.php) | heuristic | — |
| A trial whose run misses the gate asks the athlete once; "yes" counts the run, or its trial split, "no" closes the trial | [TimeTrialService.php](app/Services/Run/Plan/TimeTrialService.php) | product choice | — |
| A goal-less season's goal counts weeks that reached 85% of the planned km, not CTL growth | [SeasonGamificationContext.php](app/Services/Gamification/SeasonGamificationContext.php), [SeasonService.php](app/Services/Run/Plan/SeasonService.php) | product choice | [[#Vermeire2022]], [[#Doherty2020]] |
| The sessions, quality and rest-day season goals target 80% of what the season's plan schedules, and a kind it never schedules has no goal | [SeasonService.php](app/Services/Run/Plan/SeasonService.php) | product choice | [[#LockeLatham2002]], [[#LockeLatham2019]], [[#LeyPutz2024]], [[#Shaw2022]], [[#IliesJudge2005]], [[#Kivetz2006]] |
| Load numbers are presented as running load: long-term load, short-term load and a three-state load balance (fresh, steady, heavy); no copy reads them as fitness, readiness, overreaching, injury or soreness | [TrainingFormStatus.php](app/Services/Run/Metrics/TrainingFormStatus.php) | evidence-supported | [[#Meeusen2013]], [[#Vermeire2022]], [[#Foster1998]], [[#JonesCM2017]], [[#Smyth2022]], [[#Mountjoy2023]] |
| Heart-rate zones without a measured max or synced bands are labelled estimated, and heart-rate intent verdicts on them are marked a rough read | [HrZonesPanel.tsx](resources/js/components/settings/HrZonesPanel.tsx), [ComplianceScorer.php](app/Services/Run/Plan/ComplianceScorer.php) | evidence-supported | [[#Tanaka2001]], [[#Nes2013]], [[#RobergsLandwehr2002]] |
| No age is collected to predict a max heart rate; the default 180 and the observed-peak raise stand | [runner.php](config/runner.php) | product choice | — |
| The Race page shows the target beside the supported time, and "on track for" only in the on-track band with the supported time not behind the target | [raceGoal.ts](resources/js/lib/raceGoal.ts) | product choice | [[#VickersVertosick2016]] |
| The advised session (a recorded ease, or today's advisory) leads the day on every surface; a pinned or Race day keeps its prescription and carries the advice as a note | [PlanRenderer.php](app/Services/Run/Plan/PlanRenderer.php) | product choice | — |
| The current week's total is the week as it ends if the athlete follows the plan from today: past days at their credited km, today at its credited km once run or else its shown km, and later days at their shown, trimmed km | [CurrentWeekKm::forUser()](app/Services/Run/Plan/CurrentWeekKm.php) | product choice | — |
| A run's fallback mood follows the same effort scale as its colour | [Temari.php](app/Services/Run/Story/Temari.php) | product choice | — |
| Ordinary recalibration recomputes metrics and the future plan but keeps past prescriptions and shown-advice grades | [PlanRecalibrationService.php](app/Services/Run/Plan/PlanRecalibrationService.php) | product choice | [[a-one-time-reset-rebuilds-history-before-launch]] |
| One pre-launch reset rebuilds derived history once under the current policy | `CoachingReset::reset()` (removed 2026-10-08) | product choice | [[a-one-time-reset-rebuilds-history-before-launch]] |
| The run narration reads an effort score against the CR-10 range its planned session usually feels: easy 2–4, long 3–5, tempo 6–7, interval 8–9, none for a race or rest day | [SessionType::perceivedEffortTarget()](app/Enums/SessionType.php), [PerceivedEffortTool.php](app/Services/AI/Agent/Tools/PerceivedEffortTool.php) | heuristic (zone cut-offs published in skiers; bounds inside them and the long-run lift are chosen) | [[#SeilerKjerland2006]], [[#Foster2001]], [[#Haddad2017]] |
| A race pacing strategy centres on even pace and spreads the target at most 3% either way, as second-half minus first-half time over an even half | [PacingStrategy.php](app/Services/Run/Plan/PacingStrategy.php) | heuristic | [[#AbbissLaursen2008]], [[#FukubaWhipp1999]], [[#Dong2026]], [[#Diaz2019]], [[#Deaner2016]], [[#Gosztyla2006]], [[#Tucker2006]], [[#Renfree2013]], [[#Smyth2021]] |
| A pacing strategy defaults to a 0.5% negative split, a conservative start the outcome data cannot tell from even | [PacingStrategy.php](app/Services/Run/Plan/PacingStrategy.php) | heuristic | [[#AbbissLaursen2008]], [[#Gosztyla2006]], [[#Casado2021]], [[#Hanley2016]], [[#Dong2026]], [[#Renfree2013]], [[#Smyth2021]] |
| A pacing strategy ramps pace linearly across the km | [PacingStrategy.php](app/Services/Run/Plan/PacingStrategy.php) | heuristic | [[#Tucker2006]], [[#Ranum2021]] |
| A paced race km's watch window is its target ±2% | [PlannedSplit.php](app/Services/Run/Plan/PlannedSplit.php) | heuristic | [[#GilgenAmmann2020]], [[#Green2010]] |
| A post-run speech may not call a run's pacing even when its full km splits spread more than 4% (slowest minus fastest over fastest), twice the ±2% per-km watch window; elite even-paced records vary 1.5–1.7% | [SpeechFactCheck.php](app/Services/AI/Narrators/SpeechFactCheck.php) | heuristic | [[#Diaz2019]] |

## Sources

### DanielsGilbert1979
Daniels J, Gilbert J. *Oxygen Power: Performance Tables for Distance Runners.* Self-published, 1979. Book, no DOI. The VDOT model and its training paces; the live reference is the [VDOT calculator](https://vdoto2.com/calculator) and its [training definitions](https://vdoto2.com/learn-more/training-definitions). Grade NONE · access NR.

### OficialCasado2025
Oficial-Casado F, Priego-Quesada JI, Pérez-Soriano P. Performance prediction equation for the Valencia Marathon based on time and pacing in the half marathon. *Front Physiol* 2025;16:1718298. https://doi.org/10.3389/fphys.2025.1718298. The best independent test of VDOT found: marathon-from-half accuracy similar to a fitted regression (MAE ~5.9%), better for sub-3-hour runners, worse for slower ones. Grade COH · access ABS.

### SmythMunizPumares2020
Smyth B, Muniz-Pumares D. Calculation of critical speed from raw training data in recreational marathon runners. *Med Sci Sports Exerc* 2020;52(12):2637–2645. https://doi.org/10.1249/MSS.0000000000002412. Recreational marathoners raced at ~85% of critical speed on average. Critical speed came from each runner's best training efforts of 400 m to 5 km in the 16 weeks before the race, weighted equally, and predicted marathon time within 7.7%. Grade COH · access ABS.

### Jones2021
Jones AM, Kirby BS, Clark IE, et al. Physiological demands of running at 2-hour marathon race pace. *J Appl Physiol* 2021;130(2):369–379. https://doi.org/10.1152/japplphysiol.00647.2020. Even elite marathon pace sits just under critical speed. Grade LAB · access ABS.

### Jones2010
Jones AM, Vanhatalo A, Burnley M, Morton RH, Poole DC. Critical power: implications for determination of VO2max and exercise tolerance. *Med Sci Sports Exerc* 2010;42(10):1876–1890. https://doi.org/10.1249/MSS.0b013e3181d9cf7f. Critical speed bounds the heavy and severe domains; an effort sustainable for only ~20 minutes lies above it. Grade REV · access ABS.

### Jamnick2020
Jamnick NA, Pettitt RW, Granata C, Pyne DB, Bishop DJ. An examination and critique of current methods to determine exercise intensity. *Sports Med* 2020;50:1729–1756. https://doi.org/10.1007/s40279-020-01322-8. LT2 and critical speed mark the threshold; fixed %VO2max anchors place different people in different domains. Grade REV · access ABS.

### AllenCoggan
Allen H, Coggan A. *Training and Racing with a Power Meter.* VeloPress, 2nd ed. 2010. Book, no DOI. Origin of the CTL/ATL/TSB conventions. Grade NONE · access NR.

### Meeusen2013
Meeusen R, Duclos M, Foster C, et al. Prevention, diagnosis, and treatment of the overtraining syndrome: joint consensus statement of the ECSS and ACSM. *Med Sci Sports Exerc* 2013;45(1):186–205. https://doi.org/10.1249/MSS.0b013e318279a10a. Overreaching is a performance-based diagnosis; no load number is diagnostic. Grade CON · access FT.

### Saw2016
Saw AE, Main LC, Gastin PB. Monitoring the athlete training response: subjective self-reported measures trump commonly used objective measures: a systematic review. *Br J Sports Med* 2016;50(5):281–291. https://doi.org/10.1136/bjsports-2015-094758. Self-reported wellbeing tracks load better than objective markers. Grade SR · access FT.

### Hellard2006
Hellard P, Avalos M, Lacoste L, et al. Assessing the limitations of the Banister model in monitoring training. *J Sports Sci* 2006;24(5):509–520. https://doi.org/10.1080/02640410500244697. Fitness-fatigue parameters are unstable across athletes. Grade LAB · access FT.

### Vermeire2022
Vermeire K, Ghijs M, Bourgois JG, Boone J. The fitness-fatigue model: what's in the numbers? *Int J Sports Physiol Perform* 2022;17(5):810–813. https://doi.org/10.1123/ijspp.2021-0494. Grade REV · access ABS.

### Imbach2022
Imbach F, Sutton-Charani N, Montmain J, Candau R, Perrey S. The use of fitness-fatigue models for sport performance modelling: conceptual issues and contributions from machine-learning. *Sports Med Open* 2022;8:29. https://doi.org/10.1186/s40798-022-00426-x. Grade REV · access ABS.

### Frandsen2025
Schuster Brandt Frandsen J, Hulme A, Parner ET, et al. How much running is too much? Identifying high-risk running sessions in a 5200-person cohort study. *Br J Sports Med* 2025;59:1203–1210. https://doi.org/10.1136/bjsports-2024-109380. A single-session spike over the longest recent run carried risk; the week-to-week ratio showed no association. Grade COH · access FT.

### Nakaoka2021
Nakaoka G, Barboza SD, Verhagen E, van Mechelen W, Hespanhol L. The association between the acute:chronic workload ratio and running-related injuries in Dutch runners: a prospective cohort study. *Sports Med* 2021;51(11):2437–2447. https://doi.org/10.1007/s40279-021-01483-0. Grade COH · access ABS.

### Gabbett2016
Gabbett TJ. The training-injury prevention paradox: should athletes be training smarter and harder? *Br J Sports Med* 2016;50(5):273–280. https://doi.org/10.1136/bjsports-2015-095788. Acute:chronic workload ratios of about 0.8–1.3 carried the lowest injury risk, and week-to-week load increases above about 10% raised it. Grade REV · access FT.

### Bertelsen2017
Bertelsen ML, Hulme A, Petersen J, Brund RK, Sørensen H, Finch CF, Parner ET, Nielsen RO. A framework for the etiology of running-related injuries. *Scand J Med Sci Sports* 2017;27(11):1170–1180. https://doi.org/10.1111/sms.12883. A running-related injury follows when the cumulative load of sessions exceeds a structure's load capacity, which the athlete's training changes over time. Grade REV · access ABS.

### Impellizzeri2020
Impellizzeri FM, Tenan MS, Kempton T, Novak A, Coutts AJ. Acute:chronic workload ratio: conceptual issues and fundamental pitfalls. *Int J Sports Physiol Perform* 2020;15:907–913. https://doi.org/10.1123/ijspp.2019-0864. Grade REV · access ABS.

### Buist2008
Buist I, Bredeweg SW, van Mechelen W, et al. No effect of a graded training program on the number of running-related injuries in novice runners: a randomized controlled trial. *Am J Sports Med* 2008;36(1):33–39. https://doi.org/10.1177/0363546507307505. The weekly 10% rule did not protect novices. Grade RCT · access ABS.

### Damsted2019
Damsted C, Parner ET, Sørensen H, Malisoux L, Hulme A, Nielsen RØ. The association between changes in weekly running distance and running-related injury: preparing for a half marathon. *J Orthop Sports Phys Ther* 2019;49(4):230–238. https://doi.org/10.2519/jospt.2019.8541. Among 261 runners, 20–60% weekly increases injured more than increases under 20% at day 21 (risk difference 22.6%, 95% CI 0.9–44.3), with no difference at days 56 and 98. Grade COH · access ABS.

### Nielsen2014
Nielsen RØ, Parner ET, Nohr EA, Sørensen H, Lind M, Rasmussen S. Excessive progression in weekly running distance and risk of running-related injuries: an association which varies according to type of injury. *J Orthop Sports Phys Ther* 2014;44(10):739–747. https://doi.org/10.2519/jospt.2014.5164. Among 874 novices, progressing over 30% in two weeks went with more distance-related injuries than under 10%, not significantly (HR 1.59, 95% CI 0.96–2.66). Grade COH · access ABS.

### Soligard2016
Soligard T, Schwellnus M, Alonso JM, et al. How much is too much? (Part 1) IOC consensus statement on load in sport and risk of injury. *Br J Sports Med* 2016;50(17):1030–1041. https://doi.org/10.1136/bjsports-2016-096581. Flags rapid load change without giving thresholds. Grade CON · access ABS.

### Foster1998
Foster C. Monitoring training in athletes with reference to overtraining syndrome. *Med Sci Sports Exerc* 1998;30(7):1164–1168. https://doi.org/10.1097/00005768-199807000-00023. Monotony and strain came from 25 athletes with individual illness thresholds; the abstract states no universal monotony cutoff. Grade COH · access ABS.

### JonesCM2017
Jones CM, Griffiths PC, Mellalieu SD. Training load and fatigue marker associations with injury and illness: a systematic review of longitudinal studies. *Sports Med* 2017;47(5):943–974. https://doi.org/10.1007/s40279-016-0619-5. Monotony and strain associations with injury and illness were mixed across studies. Grade SR · access FT.

### Coyle1984
Coyle EF, Martin WH, Sinacore DR, et al. Time course of loss of adaptations after stopping prolonged intense endurance training. *J Appl Physiol* 1984;57(6):1857–1864. https://doi.org/10.1152/jappl.1984.57.6.1857. VO2max fell 7% in 21 days and settled 16% below trained by 56 days. Grade LAB · access ABS.

### MujikaPadilla2000a
Mujika I, Padilla S. Detraining: loss of training-induced physiological and performance adaptations. Part I: short term insufficient training stimulus. *Sports Med* 2000;30(2):79–87. https://doi.org/10.2165/00007256-200030020-00002. Grade REV · access ABS.

### MujikaPadilla2000b
Mujika I, Padilla S. Detraining: loss of training-induced physiological and performance adaptations. Part II: long term insufficient training stimulus. *Sports Med* 2000;30(3):145–154. https://doi.org/10.2165/00007256-200030030-00001. Grade REV · access ABS.

### Doherty2020
Doherty C, Keogh A, Davenport J, et al. An evaluation of the training determinants of marathon performance: a meta-analysis with meta-regression. *J Sci Med Sport* 2020;23(2):182–188. https://doi.org/10.1016/j.jsams.2019.09.013. Weekly distance, frequency and longest run were associated with faster times, as cohort-level associations confounded by ability. Grade MA · access ABS.

### Smyth2022
Smyth B, Maunder E, Meyler S, Hunter B, Muniz-Pumares D. Decoupling of internal and external workload during a marathon: an analysis of durability in 82,303 recreational runners. *Sports Med* 2022;52(9):2283–2295. https://doi.org/10.1007/s40279-022-01680-5. Decoupling appeared around 25 km; low-decoupling runners raced at a higher fraction of critical speed and finished faster. Grade COH · access ABS.

### CoyleGonzalezAlonso2001
Coyle EF, González-Alonso J. Cardiovascular drift during prolonged exercise: new perspectives. *Exerc Sport Sci Rev* 2001;29(2):88–92. https://doi.org/10.1097/00003677-200104000-00009. Stroke volume falls and heart rate rises after 10–20 minutes, linked to rising body temperature and dehydration. Grade REV · access ABS.

### Maunder2021
Maunder E, Seiler S, Mildenhall MJ, Kilding AE, Plews DJ. The importance of "durability" in the physiological profiling of endurance athletes. *Sports Med* 2021;51(8):1619–1628. https://doi.org/10.1007/s40279-021-01459-0. Durability, how physiological profiles degrade over prolonged exercise, is a distinct performance trait. Grade REV · access ABS.

### Racinais2015
Racinais S, Alonso JM, Coutts AJ, et al. Consensus recommendations on training and competing in the heat. *Sports Med* 2015;45(7):925–938. https://doi.org/10.1007/s40279-015-0343-6. Heat raises heart rate at a given pace; training in heat should be regulated by heart rate or effort, not pace. Grade CON · access FT.

### Sherman1984
Sherman WM, Armstrong LE, Murray TM, et al. Effect of a 42.2-km footrace and subsequent rest or exercise on muscular strength and work capacity. *J Appl Physiol* 1984;57(6):1668–1673. https://doi.org/10.1152/jappl.1984.57.6.1668. Knee-extensor strength fell after a marathon; rest recovered it better than 20–45 min/day of easy running over 7 days, and it was still below baseline on day 7 in both groups (n = 10). Grade RCT · access ABS.

### MartinezNavarro2021
Martínez-Navarro I, Montoya-Vieco A, Hernando C, et al. The week after running a marathon: effects of running vs elliptical training vs resting on neuromuscular performance and muscle damage recovery. *Eur J Sport Sci* 2021;21(12):1668–1674. https://doi.org/10.1080/17461391.2020.1857441. Returning to running at 48 h did not change CK or LDH recovery up to 8 days and improved squat jump at 96 h (n = 64). Grade CT · access ABS.

### Warhol1985
Warhol MJ, Siegel AJ, Evans WJ, Silverman LM. Skeletal muscle injury and repair in marathon runners after competition. *Am J Pathol* 1985;118(2):331–339. https://pubmed.ncbi.nlm.nih.gov/3970143/. Biopsies showed fibre damage at 1–3 days, repair at 3–4 weeks and regeneration markers at 8–12 weeks. Grade LAB · access ABS.

### VickersVertosick2016
Vickers AJ, Vertosick EA. An empirical study of race times in recreational endurance runners. *BMC Sports Sci Med Rehabil* 2016;8:26. https://doi.org/10.1186/s13102-016-0052-y. In 2,303 recreational runners Riegel was calibrated to the half marathon but much too fast for the marathon, and its error was largest in less-trained runners. Models adding weekly volume or a second race did better. Grade COH · access ABS.

### Keogh2019
Keogh A, Smyth B, Caulfield B, et al. Prediction equations for marathon performance: a systematic review. *Int J Sports Physiol Perform* 2019;14(9):1159–1169. https://doi.org/10.1123/ijspp.2019-0360. 114 equations in 36 studies, R² from 0.10 to 0.99; most omit course, sex and weather, so no single equation is recommended. Grade SR · access ABS.

### BlytheKiraly2016
Blythe DAJ, Király FJ. Prediction and quantification of individual athletic performance of runners. *PLoS One* 2016;11:e0157257. https://doi.org/10.1371/journal.pone.0157257. Individual runners have distance-dependent exponents; a 3-parameter individual model cut prediction error by about 30% against existing methods (164,746 runners). Grade COH · access ABS.

### Riegel1981
Riegel PS. Athletic records and human endurance. *Am Sci* 1981;69(3):285–290. https://pubmed.ncbi.nlm.nih.gov/7235349/. T2 = T1·(D2/D1)^1.06, fitted to world records from about 3.5 to 230 min; a fatigue factor, not physiology. Grade NONE · access NR.

### Mountjoy2023
Mountjoy M, Ackerman KE, Bailey DM, et al. 2023 International Olympic Committee's (IOC) consensus statement on Relative Energy Deficiency in Sport (REDs). *Br J Sports Med* 2023;57(17):1073–1097. https://doi.org/10.1136/bjsports-2023-106994. Low energy availability has health and performance effects that no training-load number identifies. Grade CON · access ABS.

### Tanaka2001
Tanaka H, Monahan KD, Seals DR. Age-predicted maximal heart rate revisited. *J Am Coll Cardiol* 2001;37:153–156. https://doi.org/10.1016/s0735-1097(00)01054-8. A meta-analysis of 351 studies (18,712 subjects) giving HRmax = 208 − 0.7 × age, independent of sex and activity level; any age formula is an estimate, not a measurement. Grade MA · access ABS.

### Nes2013
Nes BM, Janszky I, Wisløff U, Støylen A, Karlsen T. Age-predicted maximal heart rate in healthy subjects: the HUNT Fitness Study. *Scand J Med Sci Sports* 2013;23(6):697–704. https://doi.org/10.1111/j.1600-0838.2012.01445.x. In a large healthy cohort HRmax = 211 − 0.64 × age fitted better than 220 − age, with individual error still around ±10 bpm. Grade COH · access ABS.

### RobergsLandwehr2002
Robergs RA, Landwehr R. The surprising history of the "HRmax = 220 − age" equation. *J Exerc Physiol Online* 2002;5(2):1–10. https://www.asep.org/asep/asep/Robergs2.pdf (no DOI). The 220 − age equation was fitted by eye to about eleven heterogeneous sources and carries a 7–11 bpm prediction error. Grade REV · access ABS.

### Foster2001
Foster C, Florhaug JA, Franklin J, Gottschall L, Hrovatin LA, Parker S, Doleshal P, Dodge C. A new approach to monitoring exercise training. *J Strength Cond Res* 2001;15(1):109–115. https://pubmed.ncbi.nlm.nih.gov/11708692/. Session RPE (CR-10 × minutes) related consistently to a heart-rate zone method in cycling and basketball, so it works across modes. Grade CT · access ABS. Basis for reading the effort score as a whole-session rating in [[a-first-effort-score-re-narrates-the-run]]; load, readiness and the plan still read none ([[an-effort-score-is-collected-on-every-run]]).

### Haddad2017
Haddad M, Stylianides G, Djaoui L, Dellal A, Chamari K. Session-RPE method for training load monitoring: validity, ecological usefulness, and influencing factors. *Front Neurosci* 2017;11:612. https://doi.org/10.3389/fnins.2017.00612. Across 36 studies session RPE was valid, reliable and internally consistent in many sports, ages and both sexes. Grade SR · access ABS. Basis for [[an-effort-score-is-collected-on-every-run]].

### Wallace2014
Wallace LK, Slattery KM, Coutts AJ. A comparison of methods for quantifying training load: relationships between modelled and actual training responses. *Eur J Appl Physiol* 2014;114(1):11–20. https://doi.org/10.1007/s00421-013-2745-1. In seven runners over 15 weeks, session RPE, TRIMP and rTSS loads each fitted the measured performance response moderately to strongly. Grade COH · access ABS. Basis for [[an-effort-score-is-collected-on-every-run]].

### EmigPeltonen2020
Emig T, Peltonen J. Human running performance from real-world big data. *Nat Commun* 2020. https://pmc.ncbi.nlm.nih.gov/articles/PMC7538888/ Modelled each runner from all running activities in the 180 days before a marathon; across seasons with three or more races the mean error between model and race time was 2.0%. Grade COH · access FT.

### Hunter2023
Hunter B, Ledger A, Muniz-Pumares D. Remote determination of critical speed and critical power in recreational runners. *Int J Sports Physiol Perform* 2023;18(12):1449–1456. https://doi.org/10.1123/ijspp.2023-0276. Critical speed from habitual training data did not differ from time trials or a 3-minute all-out test. Grade XS · access ABS.

### MolinaGarcia2022
Molina-Garcia P, Notbohm HL, Schumann M, et al. Validity of estimating the maximal oxygen consumption by consumer wearables: a systematic review with meta-analysis and expert statement of the INTERLIVE network. *Sports Med* 2022;52(7):1577–1597. https://pubmed.ncbi.nlm.nih.gov/35072942/ Wearable VO2max estimates from heart rate and pace had small group bias but wide individual limits of agreement. Grade MA · access ABS.

### Bosquet2007
Bosquet L, Montpetit J, Arvisais D, Mujika I. Effects of tapering on performance: a meta-analysis. *Med Sci Sports Exerc* 2007;39(8):1358–1365. https://doi.org/10.1249/mss.0b013e31806010e0. Across 27 studies the best taper lasted about two weeks with volume cut 41–60%, and keeping intensity (ES 0.33) and frequency (ES 0.35) each beat reducing them. Grade MA · access ABS.

### Wang2023
Wang Z, Wang YT, Gao W, Zhong Y. Effects of tapering on performance in endurance athletes: a systematic review and meta-analysis. *PLoS One* 2023;18(5):e0282838. https://doi.org/10.1371/journal.pone.0282838. In endurance athletes a taper of 8–14 days had the largest effect on time-trial performance (SMD −1.47), and a 41–60% volume cut was the effective range; race distance was not tested as a moderator. Grade MA · access FT.

### ThomasMujikaBusso2009
Thomas L, Mujika I, Busso T. Computer simulations assessing the potential performance benefit of a final increase in training during pre-event taper. *J Strength Cond Res* 2009;23(6):1729–1736. https://doi.org/10.1519/JSC.0b013e3181b3dfa1. In a nonlinear training-response model, raising load 20–30% over a taper's last 3 days removed fatigue as fully as a linear taper and added a very small gain (0.01% in athletes). Grade LAB · access ABS.

### PyneMujikaReilly2009
Pyne DB, Mujika I, Reilly T. Peaking for optimal performance: research limitations and future directions. *J Sports Sci* 2009;27(3):195–202. https://doi.org/10.1080/02640410802509136. Names repeated peaking within a season as a gap in taper research. Grade REV · access ABS.

### Kiely2018
Kiely J. Periodization theory: confronting an inconvenient truth. *Sports Med* 2018;48:753–764. https://doi.org/10.1007/s40279-017-0823-y. Periodization grew from coaching tradition, and no experiment supports specific cycle or block lengths. Grade REV · access ABS.

### PfitzingerDouglas2019
Pfitzinger P, Douglas S. *Advanced Marathoning.* 3rd ed. Human Kinetics, 2019. Book, no DOI. Marathon-pace runs and long runs with marathon-pace segments concentrated in the final weeks before the race. Grade NONE · access NR.

### PfitzingerLatter2015
Pfitzinger P, Latter P. *Faster Road Racing: 5K to Half Marathon.* Human Kinetics, 2015. Book, no DOI. Race-pace repetitions and half-marathon-pace segments in the final mesocycles of 5K to half marathon schedules. Grade NONE · access NR.

### Daniels2022
Daniels J. *Daniels' Running Formula.* 4th ed. Human Kinetics, 2022. Book, no DOI. Race-specific quality in the last phase of a season, built on the VDOT training paces. Per a secondary summary, not checked against the book, its return-from-time-off table steps easy running in 3-week blocks at 33, 50, 70, 85 and 100% of the pre-break volume. Per another secondary summary, a weekly load is held for three to four weeks before it rises. Grade NONE · access NR.

### Daniels2014
Daniels J. *Daniels' Running Formula.* 3rd ed. Human Kinetics, 2014. Book, no DOI. Easy (E) running takes a minimum of about 30 minutes for most E runs. Its return-from-time-off guidance runs easy-only at about 50% then 75% of the pre-break volume after 6 to 28 days off, and in thirds at 33, 50 and 75% after up to eight weeks, the return lasting as long as the break. Read through secondary excerpts only; the table and page were not checked against the book. Grade NONE · access NR.

### HigdonNoviceHalf
Higdon H. *Novice 1 Half Marathon* training programme. Published training plan, no DOI. https://www.halhigdon.com/training-programs/half-marathon-training/novice-1-half-marathon/. A 5K race in week 6 after a 6-mile long run and a 10K race in week 9 after an 8-mile long run. Grade NONE · access FT.

### HigdonNovice5K
Higdon H. *Novice 5K* training programme. Published training plan, no DOI. A low-volume plan whose non-long days are near-equal easy runs, with no graded fractions of the long run. Grade NONE · access FT.

### HansonsMarathonMethod
Humphrey L, Hanson K, Hanson K. *Hansons Marathon Method.* VeloPress. Book, no DOI. Its Beginner plan runs its easy days at near-equal distances rather than as fractions of the long run. Grade NONE · access NR.

### Sylta2014
Sylta, Tønnessen & Seiler. *IJSPP* 2014;9:100–107. https://doi.org/10.1123/ijspp.2013-0298. Of 570 elite sessions, a continuous session with more than 15 minutes in zone 2/3 was classed as zone 2/3: a method choice, not a tested threshold. Grade XS · access NR.

### EsteveLanao2007
Esteve-Lanao J, Foster C, Seiler S, Lucia A. Impact of training intensity distribution on performance in endurance athletes. *J Strength Cond Res* 2007;21(3):943–949. https://doi.org/10.1519/R-19725.1. Over five months, runners training ~80% below the ventilatory threshold (~12% between thresholds, ~8% above) improved a 10.4 km time more than runners at ~67% / 25% / 8%. Grade RCT · access ABS.

### Seiler2010
Seiler S. What is best practice for training intensity and duration distribution in endurance athletes? *Int J Sports Physiol Perform* 2010;5(3):276–291. https://doi.org/10.1123/ijspp.5.3.276. Intensity is distributed by three zones split at the first and second ventilatory thresholds, with most training time below the first. Grade REV · access ABS.

### SeilerKjerland2006
Seiler & Kjerland. *Scand J Med Sci Sports* 2006. https://doi.org/10.1111/j.1600-0838.2004.00418.x. Session goal compared with time in zone; it gives no per-session limit. In junior cross-country skiers it split Foster's CR-10 session RPE into zone 1 ≤ 4, zone 2 between 4 and 7, and zone 3 ≥ 7, with the second ventilatory threshold falling between 6 and 7 (cut-offs from the lab's pilot work, not runners). Grade XS · access NR (cut-offs from secondary summaries of the paper).

### Hunt2015
Hunt, Fankhauser & Saengsuwan. *BioMed Eng OnLine* 2015;14:117. https://doi.org/10.1186/s12938-015-0112-7. Heart-rate on-kinetics τ ≈ 58 s, so about 95% of the steady value in roughly 3 minutes. Grade LAB · access NR.

### VanOost2025
Van Oost et al. *Sensors* 2025;25:6319. https://doi.org/10.3390/s25206319. Wrist sensors are least accurate at motion onset; walking only. Grade LAB · access NR.

### Zhang2020
Zhang et al. Meta-analysis. *J Sports Sci* 2020;38:2021–2034. https://doi.org/10.1080/02640414.2020.1767348. Wrist heart-rate mean bias −0.51 bpm. Grade MA · access NR.

### Wang2017
Wang et al. *JAMA Cardiol* 2017;2:104–106. https://doi.org/10.1001/jamacardio.2016.3340. Sample-level limits of agreement for wrist heart rate run about ±27 bpm. Grade LAB · access NR.

### Pasadyn2019
Pasadyn et al. 2019. https://doi.org/10.21037/cdt.2019.06.05. Wrist heart-rate error grows with speed. Grade LAB · access NR.

### Gillinov2017
Gillinov et al. *MSSE* 2017. https://doi.org/10.1249/MSS.0000000000001284. Wrist heart-rate error grows with speed. Grade LAB · access NR.

### Lafrenz2008
Lafrenz et al. *MSSE* 2008;40:1065–1071. https://doi.org/10.1249/MSS.0b013e3181666ed7. Heart-rate drift about 2% at 22°C against 11% at 35°C; cycling, under an hour. Grade LAB · access NR.

### Wingo2005
Wingo et al. *MSSE* 2005;37:248–255. No DOI recorded. Heart rate rose from 151 to 169 bpm at 35°C; cycling, under an hour. Grade LAB · access NR.

### KylloLanders1995
Kyllo LB, Landers DM. Goal setting in sport and exercise: a research synthesis to resolve the controversy. *J Sport Exerc Psychol* 1995;17(2):117–137. https://doi.org/10.1123/jsep.17.2.117. A meta-analysis of 36 sport and exercise studies: goal setting had a small overall effect (g = 0.34), only moderately difficult goals had a significant effect, and combining short- and long-term goals gave g = 0.48. Grade MA · access NR.

### BanduraSchunk1981
Bandura A, Schunk DH. Cultivating competence, self-efficacy, and intrinsic interest through proximal self-motivation. *J Pers Soc Psychol* 1981;41(3):586–598. https://doi.org/10.1037/0022-3514.41.3.586. Proximal subgoals produced mastery, self-efficacy and interest; distal goals had no demonstrable effect. Children's arithmetic, not sport, so it supports the mechanism only. Grade CT · access NR.

### Haugen2022
Haugen T, Sandbakk Ø, Seiler S, Tønnessen E. The training characteristics of world-class distance runners: an integration of scientific literature and results-proven practice. *Sports Med Open* 2022;8:46. https://doi.org/10.1186/s40798-022-00438-7. Toward competition, world-class runners shift intensive work from general to race-specific paces while its total stays roughly level. Grade REV · access NR.

### Casado2022
Casado A, González-Mohíno F, González-Ravé JM, Foster C. Training periodization, methods, intensity distribution, and volume in highly trained and elite distance runners: a systematic review. *Int J Sports Physiol Perform* 2022;17(6):820–833. https://doi.org/10.1123/ijspp.2021-0435. Observational studies of highly trained and elite runners describe race-specific intensity rising into the competition phase. Grade SR · access NR.

### ArcelliCanova1999
Arcelli E, Canova R. Marathon training book, 1999; the title is not verified here, and secondary summaries name it "Marathon Training: A Scientific Approach" (IAF). Book, no DOI. Cited from secondary summaries: the funnel model, where training narrows toward race pace from both sides as the race nears. Grade NONE · access NR (secondary summaries only).

### Mujika2010
Mujika I. Intense training: the key to optimal performance before and during the taper. *Scand J Med Sci Sports* 2010;20(Suppl 2):24–31. https://doi.org/10.1111/j.1600-0838.2010.01189.x. Training intensity is what maintains adaptations through a taper while volume is cut. Grade REV · access NR.

### Fokkema2020
Fokkema T, van Damme AADN, Fornerod MWJ, de Vos RJ, Bierma-Zeinstra SMA, van Middelkoop M. Training for a (half-)marathon: training volume and longest endurance run related to performance and running injuries. *Scand J Med Sci Sports* 2020;30(9):1692–1704. https://doi.org/10.1111/sms.13725. In recreational (half-)marathon runners, a longer longest training run went with faster finish times, and neither the longest run nor the weekly volume was associated with injury (997 runners); the study did not look at what pace the long runs held. Grade COH · access FT.

### Tjonna2013
Tjønna AE, Leinan IM, Bartnes AT, Jenssen BM, Gibala MJ, Winett RA, Wisløff U. Low- and high-volume of intensive endurance training significantly improves maximal oxygen uptake after 10-weeks of training in healthy men. *PLoS ONE* 2013;8(5):e65382. https://doi.org/10.1371/journal.pone.0065382. One 4-minute bout at 90% of maximum heart rate, three times a week, raised VO2max by about 10% in inactive, overweight men, against about 13% for four bouts (p = 0.08; 24 analysed); not trained runners. Grade RCT · access FT.

### GunnarssonBangsbo2012
Gunnarsson TP, Bangsbo J. The 10-20-30 training concept improves performance and health profile in moderately trained runners. *J Appl Physiol* 2012;113(1):16–24. https://doi.org/10.1152/japplphysiol.00334.2012. Sessions of three or four 5-minute blocks improved 5 km time by 48 s. Grade CT · access ABS.

### Gliemann2015
Gliemann L, Gunnarsson TP, Hellsten Y, Bangsbo J. 10-20-30 training increases performance and lowers blood pressure and VEGF in runners. *Scand J Med Sci Sports* 2015;25(5):e479–e489. https://doi.org/10.1111/sms.12356. The same format improved 5 km time by 38 s. Grade CT · access ABS.

### LockeLatham2002
Locke EA, Latham GP. Building a practically useful theory of goal setting and task motivation: a 35-year odyssey. *Am Psychol* 2002;57(9):705–717. https://doi.org/10.1037/0003-066x.57.9.705. Harder goals raise performance only while the person is committed and able to reach them. Grade REV · access ABS.

### LockeLatham2019
Locke EA, Latham GP. The development of goal setting theory: a half century retrospective. *Motiv Sci* 2019;5(2):93–105. https://doi.org/10.1037/mot0000127. Outside the laboratory, goals that cannot be reached lead to demoralization, so goals should be challenging yet attainable. Grade REV · access NR (secondary summaries only).

### LeyPutz2024
Ley C, Putz P. Efficacy of interventions and techniques on adherence to physiotherapy in adults: an overview of systematic reviews and panoramic meta-analysis. *Syst Rev* 2024;13:137. https://doi.org/10.1186/s13643-024-02538-9. Adherence is sessions done ÷ sessions prescribed, and reviews commonly call more than 70% or 80% of prescribed sessions adherent. Grade MA · access FT.

### Shaw2022
Shaw JF, Pilon S, Vierula M, McIsaac DI. Predictors of adherence to prescribed exercise programs for older adults with medical or surgical indications for exercise: a systematic review. *Syst Rev* 2022;11:80. https://doi.org/10.1186/s13643-022-01966-9. Where adherence was reported as a percentage of prescribed sessions, the mean was 80% (range 60–98%). Grade SR · access ABS.

### IliesJudge2005
Ilies R, Judge TA. Goal regulation across time: the effects of feedback and affect. *J Appl Psychol* 2005;90(3):453–467. https://doi.org/10.1037/0021-9010.90.3.453. People lowered their goals after negative feedback and raised them after positive feedback. Grade LAB · access ABS.

### Kivetz2006
Kivetz R, Urminsky O, Zheng Y. The goal-gradient hypothesis resurrected: purchase acceleration, illusionary goal progress, and customer retention. *J Mark Res* 2006;43(1):39–58. https://doi.org/10.1509/jmkr.43.1.39. Effort rises as the share of distance left to a goal shrinks. Grade CT · access ABS.

### AbbissLaursen2008
Abbiss CR, Laursen PB. Describing and understanding pacing strategies during athletic competition. *Sports Med* 2008;38(3):239–252. https://doi.org/10.2165/00007256-200838030-00004. For events longer than about two minutes, an even distribution of pace tends to improve performance. Grade REV · access ABS.

### FukubaWhipp1999
Fukuba Y, Whipp BJ. A metabolic limit on the ability to make up for lost time in endurance events. *J Appl Physiol* 1999;87(2):853–861. https://doi.org/10.1152/jappl.1999.87.2.853. Once speed drops below the fatigue-threshold speed, the best constant-speed time can no longer be matched, so time lost early is not recoverable. Grade LAB · access ABS.

### Dong2026
Dong Q, Li Z. Pacing strategy patterns and performance outcomes in marathon running: a large-scale analysis of split time data. *PLoS One* 2026;21(7):e0352808. https://doi.org/10.1371/journal.pone.0352808. 78,912 Boston finishers (2015–2017): even pacing (47.9%) had the fastest finish in every age and performance stratum, 217 vs 276 min for strong positive splitting; 82% of sub-3-hour runners paced evenly against 19.6% of casual ones. Grade XS · access ABS.

### Diaz2019
Díaz JJ, Fernández-Ozcorta EJ, Torres M, Santos-Concejero J. Men vs. women world marathon records' pacing strategies from 1998 to 2018. *Eur J Sport Sci* 2019;19(10):1297–1302. https://doi.org/10.1080/17461391.2019.1596165. Men's records sped up in the second half (ES 1.18), women's held both halves (ES 0.22); pace variation 1.53% ± 0.60 (men) and 1.68% ± 0.84 (women with male pacemakers). Grade XS · access ABS.

### Deaner2016
Deaner RO, Addona V, Carter RE, Joyner MJ, Hunter SK. Fast men slow more than fast women in a 10 kilometer road race. *PeerJ* 2016;4:e2235. https://doi.org/10.7717/peerj.2235. 191,693 Bolder Boulder 10K performances: slowing from the first 3 miles to the last 3.2 miles was 0.62% (women) and 1.62% (men) in the fastest sextile, 3.35% and 3.83% in the slowest, 1.71% and 2.02% overall (Table 1). Grade XS · access FT.

### Gosztyla2006
Gosztyla AE, Edwards DG, Quinn TJ, Kenefick RW. The impact of different pacing strategies on five-kilometer running time trial performance. *J Strength Cond Res* 2006;20(4):882–886. https://doi.org/10.1519/R-19275.1. 11 trained women, treadmill 5K with the first 1.63 km even, 3% or 6% faster than baseline: 21:11, 20:52 and 20:39, not significantly different; a 3–6% faster first mile did not harm performance. Grade CT · access ABS.

### Tucker2006
Tucker R, Lambert MI, Noakes TD. An analysis of pacing strategies during men's world-record performances in track athletics. *Int J Sports Physiol Perform* 2006;1(3):233–245. https://doi.org/10.1123/ijspp.1.3.233. In 5000 m and 10,000 m world records the first and last km were faster than the middle km, a U-shaped profile. Grade XS · access ABS.

### Renfree2013
Renfree A, St Clair Gibson A. Influence of different performance levels on pacing strategy during the Women's World Championship marathon race. *Int J Sports Physiol Perform* 2013;8(3):279–285. https://doi.org/10.1123/ijspp.8.3.279. The first quartile held 98.5% of personal-best speed against 92.4% for the last, ran the first two 5 km segments at lower relative speed than the others and was faster after 35 km; the others chose unsustainable starting speeds. Grade XS · access ABS.

### Smyth2021
Smyth B. How recreational marathon runners hit the wall: a large-scale data analysis of late-race pacing collapse in the marathon. *PLoS One* 2021;16(5):e0251513. https://doi.org/10.1371/journal.pone.0251513. Over 4 million records: sustained late-race slowing, typically after 20 miles, in 28% of men and 17% of women. Grade XS · access ABS.

### Ranum2021
Ranum M, Foster C, Camic C, et al. Effect of running velocity variation on the aerobic cost of running. *Int J Environ Res Public Health* 2021;18(4):2025. https://doi.org/10.3390/ijerph18042025. 20 trained runners near ventilatory threshold: minute-to-minute pace variation at a CV of 0, 1.4, 4.2 and 7% did not change running cost, heart rate or lactate; perceived exertion rose only at 7%. Grade CT · access ABS.

### GilgenAmmann2020
Gilgen-Ammann R, Schweizer T, Wyss T. Accuracy of distance recordings in eight positioning-enabled sport watches: instrument validation study. *JMIR Mhealth Uhealth* 2020;8(6):e17118. https://doi.org/10.2196/17118. Over reference distances of 404–4297 m, mean absolute percentage error was 3.2–6.1% across areas, 0.9–4.1% on track and field and 3.5–8.9% in urban and forest areas (all activities combined); distances were underestimated by up to 9%, with higher error when running. Grade XS · access FT.

### Green2010
Green JM, Sapp AL, Pritchett RC, Bishop PA. Pacing accuracy in collegiate and recreational runners. *Eur J Appl Physiol* 2010;108(3):567–572. https://doi.org/10.1007/s00421-009-1257-5. Without feedback, the deviation from a prescribed 400 m lap time was 2.9 ± 3.2 s for collegiate and 9.5 ± 6.6 s for recreational runners. Grade CT · access ABS.

### Casado2021
Casado A, Hanley B, Jiménez-Reyes P, Renfree A. Pacing profiles and tactical behaviors of elite runners. *J Sport Health Sci* 2021;10(5):537–549. https://doi.org/10.1016/j.jshs.2020.06.011. Recent marathon world records were run at even pace; athletes with more modest aims than a championship medal are advised to adopt a realistic pace in the initial stages of long-distance races. Grade REV · access ABS.

### Hanley2016
Hanley B. Pacing, packing and sex-based differences in Olympic and IAAF World Championship marathons. *J Sports Sci* 2016;34(17):1675–1681. https://doi.org/10.1080/02640414.2015.1132841. Medallists held even pace from 10 km; marathon runners are advised to run with rivals of similar ability provided they start conservatively, and women's more conservative start meant fewer dropped out. Grade XS · access ABS.

### Machado2015
Machado FA, Kravchychyn ACP, Peserico CS, da Silva DF, Mezzaroba PV. Reproducibility of the performance in running events of 5 and 10 km in running track. *Rev Bras Ciênc Esporte* 2015;37(3). https://doi.org/10.1016/j.rbce.2012.09.002. 31 recreational men ran a track 5K twice with no familiarisation: ICC 0.94, CV 3.44%, no test-retest difference. Grade XS · access ABS.

### Laursen2007
Laursen PB, et al. Reliability of time-to-exhaustion versus time-trial running tests in runners. *Med Sci Sports Exerc* 2007;39(8):1374–9. https://doi.org/10.1249/mss.0b013e31806010f5. After familiarisation, trained runners' 5K time trial varied with a CV of 2.0%, against 15.1% for a run to exhaustion. Grade LAB · access ABS.

### HurstBoard2017
Hurst P, Board L. Reliability of 5-km running performance in a competitive environment. *Meas Phys Educ Exerc Sci* 2017;21(1):10–14. https://doi.org/10.1080/1091367X.2016.1233421. Two parkruns by 15 course-familiar runners: CV 0.95%, typical error 14.7 s. Grade XS · access ABS.

### EsteveLanao2008
Esteve-Lanao J, Lucia A, de Koning JJ, Foster C. How do humans control physiological strain during strenuous endurance exercise? *PLoS One* 2008;3(8):e2943. https://doi.org/10.1371/journal.pone.0002943. Competitive non-elite runners spent about 80–85% of a 5K or 10K race above the heart rate at their second ventilatory threshold. Grade XS · access FT.
