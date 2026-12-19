---
title: A goal out of reach is said, with a way forward
description: The Race page says when race day runs a target training can't match, and when the longest run falls short of the race, and offers a nearer target or a later race that the engine shows closes the gap. The runner decides.
tags: [decision, run, plan]
status: accepted
reviewed: 2026-12-18
code_refs:
  - app/Services/Run/Plan/LongRunReach.php
  - app/Services/Run/Plan/PlanForecast.php
  - app/Services/Run/Plan/RacePresenter.php
  - app/Services/Run/Plan/RaceAmbitionAssessor.php
  - app/Http/Controllers/RaceKeptController.php
  - resources/js/components/race/SteppingStoneCard.tsx
  - resources/js/components/race/LongestRunCard.tsx
  - resources/js/components/race/RaceGoalForm.tsx
  - resources/js/components/plan/PlanRaceCard.tsx
  - tests/Unit/Services/Run/Plan/LongRunReachTest.php
---

> **Partly superseded (2026-12-18) by [[a-10k-trial-waits-until-the-single-run-cap-holds-it]].** A low-volume runner's trial is now a 5K until a 10K fits under the single-run cap, so the 8 km gap measured here is much smaller.

# A goal out of reach is said, with a way forward

**Status:** Accepted (2026-12-18). Decisions #2682 and #2685, built in #2694. Partly supersedes rule 3 of [[a-stepping-stone-for-an-unsupported-goal]] (the card's wording), and takes the reachable distance from the forecast where [[only-the-long-run-reaches-for-the-race-distance]] named `LongRunBuildUp`.

## Context

An unsupported goal trains at a stepping-stone pace and still races the stated time, and nothing said so. A race up to 25 km aims for a long run at the race distance, staged by the 110% cap, so a low-volume runner can reach race day short of it without being told.

## Decision

**1. Two cards on Race, one line on Plan** (owner choice). The stepping-stone card of an `unsupported` goal says that training uses paces in reach and race day still runs the target. A second card says how far the longest run gets. Plan's race card carries the distance line alone, because its figures already show the time gap.

**2. Only an unsupported goal gets the time message** (owner choice). An ambitious one is a normal stretch and keeps the plain card; `low_evidence` and `unknown` have no supported time to trust.

**3. The distance message shows under 90%** of the race, or of the longest run the plan ever asks this runner for where that is shorter (owner choice). The second half covers a half-marathon runner held at two and a half hours: the plan gave them all it aims for, so there is nothing to say. Past 25 km the plan never aims for the race distance, and while increases are held the forecast isn't ready, so both stay silent.

**4. The distance comes from the forecast.** [PlanForecast::following()](app/Services/Run/Plan/PlanForecast.php) plans and follows every week to race day. `LongRunBuildUp` read up to 8 km lower in simulation, because it can't see a time trial that becomes the longest run. A longer run from earlier in the season counts too.

**5. Offers are honest.**
- *A nearer target* is the stepping-stone time, which reads as on track once taken: the band is now decided on that time, since rounding left half of all supported times just outside it.
- *A later race day* is found by planning toward it as if it were saved today, whole weeks later, up to sixteen. Only a day that brings the long run all the way is offered.
- The time card's later race names no day. The forecast holds fitness as it stands, so it can't say when a target becomes realistic.
- *Another weekly run is not offered.* It added 1 km at most over 80 simulated races and never closed a gap: the long run grows by 10% at a time however many runs the week has.

**6. Nothing changes by itself.** An offer opens the race form filled in, and the usual save replans ([[a-race-event-keeps-its-season]]). "Keep" stores `target_kept_at` or `date_kept_at` on the race: the figures stay, the offer goes, and it returns only when the date or target changes (owner choice).

**7. Near race day** the distance card says it is too late to add more safely, from the first taper week. Race week carries no offers.

## Why 90%

- *Measured, in half-marathon runners:* the longest training run averaged 19.3 km, about 91% of the race. A longest run past 21 km went with a faster finish than one of 15 to 21 km, while one under 15 km showed no difference ([[coaching-evidence#Fokkema2020]]). So the 90% describes what runners usually do, not a threshold that costs time.
- No study tests a cut-off, or the 10K. **Product definition.**

## Rejected

- **One card for both, or lines with the details on tap:** the first reads oddly when one half applies, the second hides the offer.
- **Saving straight from the offer:** a real race is rarely on the exact day.
- **A push or Telegram message.**

## Consequences

- Looking for a later race plans the season about five times, so it loads after the rest of the page.
- A runner told 7.7 km who then misses weeks will see a lower figure, and one who runs more a higher one.

## See also

- [[race-projection]], [[plan-periodizer]], [[the-weeks-ahead-are-a-forecast-of-following-the-plan]]
