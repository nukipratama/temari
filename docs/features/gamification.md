---
title: Gamification (cards, rarities, badges, milestones)
description: The reward engine — how a run becomes a card with rarity, badges and a special move, plus milestones, PRs, season goals and the weekly streak.
tags: [feature, gamification]
status: living
reviewed: 2026-10-21
code_refs:
  - app/Services/Run/Story/RunCardFactory.php
  - app/Services/Run/Story/CardContext.php
  - app/Actions/Run/Story/BuildCardContextAction.php
  - app/Services/Run/Story/BadgeEvaluator.php
  - app/Services/Run/Story/RarityScorer.php
  - app/Services/Run/Story/SpecialMoves.php
  - app/Services/Run/Story/Temari.php
  - app/Actions/Gamification/DetectActivityMilestonesAction.php
  - app/Services/Gamification/SeasonGoalResolver.php
  - app/Services/Gamification/SeasonRecordBuilder.php
  - app/Services/Gamification/SeasonGamificationContext.php
  - app/Services/Run/Plan/SeasonService.php
  - resources/js/components/trends/panels/FitnessPanel.tsx
  - app/Models/RunCard.php
  - app/Models/StreakRestToken.php
  - app/Services/Gamification/StreakSettlementService.php
  - app/Console/Commands/Gamification/SettleStreakTokensCommand.php
  - app/Models/PersonalRecord.php
---

# Gamification

Gamification isn't a page — it's an engine that runs as each activity is ingested. The visible payoffs (cards, rarities, records) surface across [[cards-collection]] and [[records]]; badges surface on the share card, PRs on `/records` and [[profile]]'s records card. This note describes the engine and where each piece is wired.

**No dedicated route** — this is a service-layer engine, not a page.

## System dependencies

- **Ingestion** — `RunCardFactory` is invoked by the [[run-ingest-pipeline]] during activity ingest.
- **AI narration** — `Temari` writes `StoryLine` rows (mood, speech) that the [[ai-pipeline]] narrators reference.
- **Training metrics** — PRs are detected by `PersonalRecords` using data from [[stream-analysis]] and [[training-load-metrics]].
- **Data model** — `RunCard`, `PersonalRecord` shapes in [[data-model]].

## A run becomes a card

[RunCardFactory](../../app/Services/Run/Story/RunCardFactory.php) (`build(Activity, ActivityDetail): RunCard`) is the entry point, but it only orchestrates and persists: it resolves the PR flag (sticky, and never claimed while an earlier run is still awaiting hydration), delegates the **badges** (weather, distance bracket, splits, streak) and the **rarity** score, names a **special move**, writes the row and queues the reveal. It is invoked from the ingest pipeline ([ActivityPipeline](../../app/Services/Run/Ingest/ActivityPipeline.php)). A card's `pr_set` means *this run set a record on the day it was run, given every earlier run*. The backfill drain hydrates oldest-first ([[chronological-hydration-drain]]), so a card is judged against its complete past the moment it lands. Every record write re-judges the athlete's cards once it commits, in [PersonalRecords](../../app/Services/Run/Metrics/PersonalRecords.php)`::storeWholeRunRecords`' walk under the athlete's lock, so a backdated upload, a delete or a concurrent ingest corrects every card whose flag it changed, along with the post-run mood that reads it. [RecomputeCardClaimsAction](../../app/Actions/Run/Story/RecomputeCardClaimsAction.php) replays the same verdict under the same lock when a drain settles, for the cards that walk left alone while earlier runs awaited hydration.

The scoring rules themselves are pure. Everything that needs the user's whole history is resolved up front by [BuildCardContextAction::__invoke()](../../app/Actions/Run/Story/BuildCardContextAction.php) into a [CardContext](../../app/Services/Run/Story/CardContext.php) (first run ever, first distance bracket, weekly consistency, day streak, athlete max HR); [BadgeEvaluator::evaluate()](../../app/Services/Run/Story/BadgeEvaluator.php) and [RarityScorer::score()](../../app/Services/Run/Story/RarityScorer.php) then read facts off that context and never touch the database. The builder folds the first-run, first-bracket and weekly-consistency counts into a single conditional aggregate, so a card costs two whole-history queries rather than four.

The rarity isn't a coin flip: [RarityScorer::score()](../../app/Services/Run/Story/RarityScorer.php) folds a handful of run signals (distance, pace, weather, the earned badge set, PRs, and executing a planned Tempo/Interval session at or faster than its prescribed pace) into a single number, and [fromScore()](../../app/Services/Run/Story/RarityScorer.php) buckets that number into a tier. Tune the tier boundaries there, not in the callers.

**The quality-execution point decouples rarity from distance.** Before it, a well-executed easy run could reach Rare (7-8) but never Epic/Legendary without distance or a PR — the non-distance/non-PR ceiling was 8. `BuildCardContextAction` now also looks up whether a [PlannedSession](../../app/Models/PlannedSession.php) (see [[plan-periodizer]]) existed for the run's date and was a quality session type; if the run's actual pace met or beat that session's prescribed [PaceBand](../../app/Enums/PaceBand.php), `CardContext::$qualitySessionPaceMet` is true and the score gets +2, raising that ceiling to 10 — a well-executed *quality* run now has its own path to the top tiers.

**The badge count's contribution is capped.** Badges stack with circumstance rather than merit — a hot, rainy, pre-dawn long run collects several without being remarkable — so an uncapped count dominated the score and made Rare the single most common tier, covering half of all cards. The ceiling keeps badges as one signal among several rather than the deciding one.

**The tier boundaries are fitted, not chosen.** The cap alone didn't settle it — as the corpus grew, Uncommon drifted into being the most common tier again (31.5% against Common's 24.4% on the 127-run demo corpus). [run:compare-recalibration](../../app/Console/Commands/Run/CompareRecalibrationCommand.php) recomputes every stored run under the current rules and prints the score percentiles, and the boundaries are read straight off that table so Common is modal again. The last fit read the cutoffs off that corpus's percentiles p50=4, p75=6, p90=8 and p95=9 and landed on Common 50%, Uncommon 25%, Rare 15%, Epic 5% and Legendary 5%. Re-run the command before moving them, and read the percentile table it prints rather than guessing.

Effort badges are read against the athlete's max HR, so a stale max quietly distorts them: `all_out` (hard) landed on 69% of runs while `easy_miles` (easy) fired on none at all, since its 70%-of-max bar describes a recovery jog rather than the easy run a Z2 session actually is. Both thresholds now sit where runners would recognise the effort, and max HR self-corrects during ingest (see [[stream-analysis]]).

The result persists to the `run_cards` table via [RunCard](../../app/Models/RunCard.php): `rarity` is a string column cast to the `Rarity` enum, `badges` casts to an array, and `special_move` holds the name. The model exposes `forUser()` for the collection views.

**Two badges retired: `Berturut`/`streak` (7-day) and `Rajin`/`habit_forming` (3-day).** Both keyed off `CardContext::$consecutiveDaysBefore`, a daily-consecutive counter — a completely different signal from the weekly streak (`WeeklySnapshot::consecutiveWeekStreak()`), which still drives `StreakRemindCommand` untouched. `Badge` now has 16 cases (was 18 after the holiday badge was retired). The frontend's `BADGE_LABELS`/`BADGE_ABILITY` catalog and its `prettyBadge()` fallback have since been deleted: nothing read them.

[SpecialMoves](../../app/Services/Run/Story/SpecialMoves.php) (`pick(...)`) deterministically chooses a thematic name (e.g. "Closing Kick", "Easy Miles", "Red Line") from buckets keyed on zone distribution and pace — same run, same name, every time.

[Temari](../../app/Services/Run/Story/Temari.php) wraps the mascot's reaction: it maps run metrics and the user's current vibe to a mood (blazing, easy, wobbly, gassed, overloaded, chill) and writes a `StoryLine`, so the card carries a voice, not just numbers.

## Milestones

[DetectActivityMilestonesAction](../../app/Actions/Gamification/DetectActivityMilestonesAction.php) fires the one-off celebration moments when an activity is newly ingested: first-ever distance bracket, first-ever pace, a PR, a new longest run. It is idempotent — guarded by a `milestones_detected_at` marker so re-ingesting the same activity never re-fires the confetti.

## Personal records

A PR is written by `app/Services/Run/Metrics/PersonalRecords` via `updateOrCreate` into the `personal_records` table — [PersonalRecord](../../app/Models/PersonalRecord.php) holds `category`, `value_sec` and `set_at`. Each write also appends a [PersonalRecordStep](../../app/Models/PersonalRecordStep.php), the history the Records screen draws. See [[records]].

## Accessory unlocks (removed)

The 25-key accessory catalog is **gone**, and with it the `user_unlocks` table,
both grant actions, `GoalResolver`, `GamificationContext`, the two config
catalogs, the `unlock` inbox kind and `UnlockGrantedNotification`. Its last page
was deleted; what remained afterwards was an engine granting rows that
nothing read, plus one inbox kind and a narration fact about a shelf the user
could not see. The two season-scoped rewards that borrowed `UserUnlock`'s row
shape — the rest-day tiers and the season track — went with it, since the rail that drew them had
already been cut. Git history holds the catalog.

## Season goals and the rest-day reward

A [Season](../../app/Models/Season.php) is the training arc `Season IS the training block` refers to — race-oriented (ends on `race_date`) or self-scaled (a fixed rolling 12-week block, matching `Periodizer::HORIZON_WEEKS`). [SeasonService::ensureCurrent()](../../app/Services/Run/Plan/SeasonService.php) auto-cycles it: called from both `Periodizer::regenerate()` and `PlanPageAssembler`, it closes the current season early and opens the other mode when a `RaceGoal` is set or cleared mid-season (mirroring `Periodizer`'s own "mode switch takes effect at the next call" rule), and rolls a self-scaled season into a fresh one once its 12 weeks expire — always without a gap or overlap. Every user gets a real season from their first Plan-tab view, before any plan has even been regenerated. Editing the race keeps its season; only a new race, a cleared race or an expiry opens another ([[a-race-event-keeps-its-season]]). A season's record keeps process (the training goals) and performance (the race result against its target) apart, stores both when the season closes, and reads a race that is still unconfirmed as pending, never as a miss ([[a-race-outcome-is-confirmed-not-assumed]]).

[SeasonGoal](../../app/Models/SeasonGoal.php) rows generate at season creation: total sessions completed, total quality (Tempo/Interval/Race, time trials excepted, [[a-season-with-no-supported-time-gets-a-baseline-trial]]) sessions completed, a longest-long-run goal and rest days honored. The sessions, quality and rest-day targets then follow the plan: `SeasonService::recountPlannedGoals()` sets each to 80% of the season's planned rows of that kind, rounded up, on every regeneration and again when the season settles, and removes a goal whose kind the plan never schedules ([[season-goal-targets-follow-the-plan]]). A goal-less season adds a consistency goal, "Run your planned volume week by week" ([SeasonService::consistencyGoal()](../../app/Services/Run/Plan/SeasonService.php)): its target is the number of Sundays in the season, and a week counts when its actual km reached 85% of that week's recorded `prescribed_km` ([SeasonGamificationContext](../../app/Services/Gamification/SeasonGamificationContext.php)). A settled season keeps the CTL goal it was created with ([[a-goalless-season-counts-consistent-weeks]]). The long-run target is the season's longest planned long run in both modes, so no goal asks for a session the plan never schedules; a race season's target is the longest run the runner can build to under the 110% single-run cap, every week run as written ([LongRunBuildUp](../../app/Services/Run/Plan/LongRunBuildUp.php), [[only-the-long-run-reaches-for-the-race-distance]]), which can fall short of the readiness distance ([[a-race-block-never-prescribes-below-habit]]). Its race-margin goal is appended once, on the first call on or after block open ([[the-block-opens-on-a-computed-date]]). Its `season_peak_weekly_km` goal, "Run your peak training week", follows from the first regeneration on or after block open: [FreezePeakWeekGoalJob](../../app/Jobs/Run/FreezePeakWeekGoalJob.php) sizes it from the forecast's biggest week before race week and stamps `target_frozen_at`, after which its target never moves ([[the-peak-week-goal-is-sized-by-the-forecast]]). [SeasonGoalResolver](../../app/Services/Gamification/SeasonGoalResolver.php) resolves `current` live by reading each goal's `metric` string against a [SeasonGamificationContext](../../app/Services/Gamification/SeasonGamificationContext.php), scoped to the season's date range. The goals render as the goal line on [[profile]]'s season card; Plan shows the season without them ([[plan-periodizer]]).

**Rest days honored is a goal, not a `Badge`.** Every `Badge` grant requires a real ingested `Activity` (`run_cards.activity_id` is a required unique FK) — a rest day, by definition, has none. "Honored" = a `PlannedSession` with `session_type = Rest` where no `Activity` was logged that date (never a day with no `PlannedSession` row at all — that's simply unplanned, not honored). It counts as one of the `SeasonGoal` rows instead, under the `season_rest_honored` metric, resolved live like the others rather than granted by any hook — which suits a signal that is an absence rather than an arrival.

Goal targets are generated scaled to the season's own length ([SeasonService](../../app/Services/Run/Plan/SeasonService.php)), so a short race-oriented season and a 12-week self-scaled one both track comparably. Crossing a season boundary opens a fresh set and **revokes nothing** — a closed season keeps its own rows. [SeasonRolloverTest](../../tests/Feature/Gamification/SeasonRolloverTest.php) pins that.

## Rest tokens and the weekly streak

The weekly streak (`WeeklySnapshot::consecutiveWeekStreak()`) hard-resets to 0 as soon as one full week closes with no run. A **rest token** forgives exactly one such week, so a week lost to illness or a taper does not cost the streak.

- **Accrual** — one token every 4th streak week, matching the periodizer's own 3-build-1-deload cycle (`PhaseSchedule`), so a token lands as a deload week comes due. At most `StreakSettlementService::MAX_HELD` are held at once, which is what stops a long streak banking enough weeks to make itself meaningless.
- **Spending is automatic**, at week close, and only when forgiving the week would actually bridge to a week the user ran — a token is never burned by a user with no streak to save. There is no surface on which a user could play one, and a token you have to remember would fail the runner it exists to protect.
- **A forgiven week bridges the streak without counting toward it.** The user did not run, so the number does not grow.
- Nothing is revoked when a streak breaks; the counter resets and the collection is untouched.

[SettleStreakTokensCommand](../../app/Console/Commands/Gamification/SettleStreakTokensCommand.php) (`streak:settle`, hourly) queues chronological settlement from each athlete's durable cursor. A first run deterministically rebuilds available history; later runs process bounded batches until the cursor reaches the latest closed week. It runs every hour and queues only athletes still behind or marked dirty, so a missed run catches up on the next tick, a new or dirty athlete is settled within the hour, and an hour with nobody behind is one query. No recap reads the streak; the weekly profile voice does, and each athlete's voice waits for their own settlement (see [[scheduler]]).

The streak, the open week's stake, and the held rest weeks have no panel of their own now: Profile's season & streak panel was deleted, and its replacement [SeasonCard](../../resources/js/components/profile/SeasonCard.tsx) draws the season and one goal line only. Nothing renders a control to play a rest week, since there is nothing to play. Trends' badge board was then cut too, and the fitness panel's own doc comment lists "no badge chips" ([FitnessPanel](../../resources/js/components/trends/panels/FitnessPanel.tsx)), so the week streak has no chip there either. See [[plan-periodizer]] and [[profile]].

## Badge milestones

The standalone badge board (`/badges`) retired once its content moved onto `/trends`, and Trends' badge board was then cut too. The Trends fitness panel renders no badge chips: [FitnessPanel](../../resources/js/components/trends/panels/FitnessPanel.tsx) draws the CTL line, its load balance band, the range chip and a scrub readout, and its doc comment says "no badge chips". A card's badges are stored on the `run_cards` row and drawn on the share card, where [ShareCardModal](../../resources/js/components/card/ShareCardModal.tsx) offers a `badges` toggle. The frontend's `BADGE_LABELS`/`BADGE_ABILITY` catalog that once fed the name/criterion text has been deleted: nothing read it. Rest days honored aren't part of this list — that's a `SeasonGoal`, with no `Badge` case and no earned-activity date.

## See also

[[data-model]] · [[run-ingest-pipeline]] · [[cards-collection]] · [[records]] · [[temari-mascot]] · [[vibe-and-mood]]
