---
title: A season with no supported time or no quality slot gets a baseline trial
description: A season with no supported time, or with no quality slot, opens with an all-out 5K in its second week, the 6-week cadence following; a trial with no aim is confirmed on heart rate or by asking, and a week with no quality slot puts any due trial on its first easy run.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-14
code_refs:
  - app/Services/Run/Plan/TimeTrial.php
  - app/Services/Run/Plan/TimeTrialSchedule.php
  - app/Services/Run/Plan/Periodizer.php
  - app/Services/Run/Plan/PlanInputs.php
  - app/Services/Run/Plan/PlanInputsGatherer.php
  - app/Services/Run/Plan/TimeTrialService.php
  - app/Services/Run/Plan/SessionPurpose.php
  - app/Services/Run/Plan/SeasonService.php
  - app/Services/Gamification/SeasonGamificationContext.php
  - app/Services/Run/Plan/QualityOverride.php
  - app/Services/Run/Plan/NextWeekOutlook.php
  - resources/js/lib/plan.ts
  - tests/Unit/Services/Run/Plan/TimeTrialScheduleTest.php
  - tests/Feature/Plan/TimeTrialPlanTest.php
  - tests/Feature/Plan/BaselineTimeTrialRegenerationTest.php
---

> **Clarified (2026-12-14), #2653.** Rule 2's 4 clear weeks count from the week the baseline actually lands, stored or placed, not its due week, so a baseline that slipped late and a count-back trial pulled a week early out of a deload never land 2 weeks apart. A baseline whose retry was skipped too ran no effort and holds no clear weeks.

# A season with no supported time or no quality slot gets a baseline trial

**Status:** Accepted (2026-12-14). Decision #2635. Supersedes two parts of [[a-time-trial-every-six-weeks]]: the consequence that a season without a supported time gets no trials, and the rule 5 clause that a week with no quality slot cannot hold a trial. The rest of that decision, and [[a-moved-time-trial-may-land-three-weeks-out]], stand.

## Context

A trial only ever replaced a quality slot, and its aim was the supported time, so a season with no supported time scheduled no trial at all. A two-run week gets its one tempo only when the athlete has a VDOT estimate and at least 2 runs in each of the last 6 weeks ([TrainingBaseline::weekLayout()](app/Services/Run/Plan/TrainingBaseline.php)). Measured on prod on 2026-12-13: a two-run athlete with no performance evidence had never had a quality session or a trial, so the VDOT their paces rest on could never update.

## Decision

1. **Baseline due week.** When the season has no supported time ([PlanInputs](app/Services/Run/Plan/PlanInputs.php) `timeTrialAimSec` is null) or no quality slot (`PlanInputs::hasQualitySlot()`: fewer than 3 runs a week, unless a two-run week holds its tempo), a trial falls due in the season's second week (`TimeTrialSchedule::BASELINE_WEEK`). The existing move rule carries it to the third week when the second cannot hold it ([TimeTrialSchedule::dueWeeks()](app/Services/Run/Plan/TimeTrialSchedule.php)).
2. **The cadence follows.** A season with no race counts every 6 weeks from the baseline. A race season keeps its count-back weeks that fall more than 4 weeks after the baseline (`TimeTrialSchedule::BASELINE_CLEAR_WEEKS`), confirmed or still pending; the baseline's trial carries a `baseline` mark in its context, so the schedule keeps the baseline and its clear weeks once a confirmed baseline gives the season an aim, so two all-out efforts never land a week or two apart. The recent-evidence skip of [[a-time-trial-every-six-weeks]] rule 4 drops a later count-back trial that a confirmed baseline already covers when the season's trial distance is 5K. In a half or marathon season, a 10K count-back trial still follows a confirmed 5K baseline: different distance, accepted.
3. **No aim, or no quality slot.** With no supported time, or with no quality slot, the trial is a 5K whatever the race; with no supported time it has no pace ([TimeTrial::prescription()](app/Services/Run/Plan/TimeTrial.php)). Its gate has only the heart-rate test, average heart rate in zone 4 or above; any other run on the day gets the existing ask ([TimeTrial::gate()](app/Services/Run/Plan/TimeTrial.php), [TimeTrialService](app/Services/Run/Plan/TimeTrialService.php)). A confirmed baseline writes `Test` evidence like any trial, so the supported time, the VDOT and later trials' aims exist from then on.
4. **Placement.** A week whose quality slots are all gone or eased puts any due trial, baseline or cadence, on its first Easy run at least two days from every long run (next week's included) and hard day, which becomes an Interval (5K) or Tempo (10K) day carrying the trial, its reason "a time trial in place of an easy run" ([Periodizer](app/Services/Run/Plan/Periodizer.php) `firstEasyDate()`). A day a race recovery keeps easy is skipped. When no Easy run is two days clear, the trial replaces the week's long run, its reason "a time trial in place of the long run", and an Easy run next to it stays as the recovery run around the effort: a two-run athlete with a Saturday long run and a Sunday easy run runs the trial on Saturday. A week the fatigue rule cut (`quality_delta` below 0) still postpones the trial, as [[a-moved-time-trial-may-land-three-weeks-out]] requires.
5. **Unmeasured demanding work.** A week holding demanding work with unmeasured hard minutes takes no aimed trial. A trial with no aim is placed anyway, since that athlete has no VDOT to measure hard minutes against. The hard-minute ceiling still trims the other sessions and leaves the trial whole.
6. **What the athlete sees.** A trial with no aim reads "baseline trial", its target "all-out · no pace yet" (`UNAIMED_TRIAL_LABEL`, `UNAIMED_TRIAL_TARGET` in [plan.ts](resources/js/lib/plan.ts)), and its purpose "a first all-out 5K, so the plan learns your fitness and sets your paces from it." ([SessionPurpose](app/Services/Run/Plan/SessionPurpose.php)). A retry of a skipped baseline reads "another go at your baseline 5K, so the plan can set your paces from it." The bring-back offer and the next-week note name a dropped baseline "baseline trial" (`TimeTrial::noun()`, a `baseline` flag on the stored drop records). It carries the same warmup hint as every trial and has no pacing splits or bar graph. Narrators get its distance with a null `aim_time`.
7. **Season goals.** A time-trial day never counts as a quality session for the season's quality goal, planned or completed ([SeasonService](app/Services/Run/Plan/SeasonService.php), [SeasonGamificationContext](app/Services/Gamification/SeasonGamificationContext.php)), so a two-run athlete whose only Interval or Tempo days are trials gets no quality goal.
8. **Unchanged.** Deload weeks and the last 2 weeks before race week stay trial-free ([PreRaceWindow](app/Services/Run/Plan/PreRaceWindow.php)).

**Evidence.**
- *Reliability of a 5K time trial, measured.* Recreational men on a track ran a 5K twice with no familiarisation: ICC 0.94, CV 3.44% (Machado et al. 2015, *Rev Bras Ciênc Esporte* 37(3), [doi:10.1016/j.rbce.2012.09.002](https://doi.org/10.1016/j.rbce.2012.09.002)). After familiarisation, trained runners' 5K time-trial CV was 2.0%, against 15.1% for a run to exhaustion (Laursen et al. 2007, *Med Sci Sports Exerc* 39(8):1374–9, [doi:10.1249/mss.0b013e31806010f5](https://doi.org/10.1249/mss.0b013e31806010f5)). Two parkruns by course-familiar runners: CV 0.95% (Hurst & Board 2017, *Meas Phys Educ Exerc Sci* 21(1):10–14, [doi:10.1080/1091367X.2016.1233421](https://doi.org/10.1080/1091367X.2016.1233421)). A planned 5K is therefore a repeatable reading, and a better one than asking the athlete for an old result.
- *Heart rate as the effort check, measured.* Competitive non-elite runners spent about 80–85% of a 5K or 10K race above the heart rate at their second ventilatory threshold (Esteve-Lanao et al. 2008, *PLoS One* 3(8):e2943, [doi:10.1371/journal.pone.0002943](https://doi.org/10.1371/journal.pone.0002943)). Those runners were competitive, not recreational; no peer-reviewed %HRmax figure for recreational 5K runners was found.
- *Testing at the start of a block, then every few weeks, convention.* Utzschneider has the runner time an all-out mile before the plan starts "to obtain a baseline time" and read VDOT paces from Daniels' tables (*Mastering Running*, Human Kinetics, excerpt "Perfecting Your Mile"). Friel places his field test early in Base and repeats it about every 4 to 8 weeks ([joefrieltraining.com](https://joefrieltraining.com/)). Daniels raises VDOT no more often than every 4 to 6 weeks without a race (V.O2 Q&A at news.vdoto2.com, 2018; the book text was not checked).

**Heuristic, no source:** the second-week placement. The conventions above test at the very start of a plan; week 2 gives the athlete one week of the plan first and leaves the third week for a move. No study was found that measures a learning effect between a first and second 5K run, and the only measured familiarisation result found is from cycling (Hibbert et al. 2017, *Front Physiol* 8:488). `BASELINE_WEEK` stays a named constant.

**Heuristic, no source:** the 4 clear weeks after a baseline, read from the 4-to-8-week retest conventions above.

**Heuristic, no source:** a trial with no aim carries 30 prescribed hard minutes (`TimeTrial::UNAIMED_HARD_MINUTES`), a marker that the day is hard work. That athlete has no VDOT, so no hard-minute budget reads it.

## Consequences

- Every athlete with no supported time, and every two-run athlete without the tempo, gets a 5K trial on the next regeneration: in the current week when the season's second week has passed and no trial has run in that cycle.
- A trial week sits outside the volume floor as before ([[trial-weeks-and-eased-taper-days-sit-outside-the-floor]]). A trial on an easy slot changes that week's volume by the difference between the easy run and 5 km; a trial in place of the long run drops that week's long run.
- Rollout: the weekly `plan:regenerate` picks it up; past days are untouched.

## See also

- [[a-time-trial-every-six-weeks]], [[a-moved-time-trial-may-land-three-weeks-out]], [[plan-periodizer]], [[coaching-evidence]]
