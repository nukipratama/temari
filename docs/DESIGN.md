---
title: temari — System Design
description: Apex overview of what temari is, its design principles, subsystems, and data lifecycle
tags: [architecture, moc]
status: living
reviewed: 2026-10-09
code_refs:
  - app/Services/Run/Ingest/ActivityPipeline.php
  - app/Services/AI/AnalysisService.php
  - app/Models/AI/Analysis.php
  - app/Services/Strava/StravaClient.php
  - routes/console.php
  - config/database.php
---

# temari — System Design

The home/hub for the knowledge base. The README introduces the product and [CONTRIBUTING.md](CONTRIBUTING.md) covers local setup; this explains how it's *built and why*. For detail, follow the section maps: [[architecture/index|Architecture]] · [[decisions/index|Decisions (ADRs)]] · [[features/index|Features]].

## What it is

A personal running companion: it connects to Strava, ingests each run, computes proper running metrics, turns runs into collectible gamified cards, and narrates them as temari — a running companion drawn as one line-art face, a training partner who keeps score against the runner's own past. The gimmick (cards, vibes, temari's narration) is the point, layered on a correct run-tracker core — but user-facing surfaces and narration inputs aren't mutually exclusive: any running metric shown directly to the runner (VDOT, threshold pace, training paces, …) can still be something Temari reads and speaks to.

## Core design principles

- **Cost-predictable LLM.** A failed block gets a bounded automatic retry (`Analysis::MAX_SELF_HEAL_ATTEMPTS`) and then dead-letters for a manual re-trigger. Dispatch is idempotent and windowed so the same recap is never re-billed, and a per-athlete daily cost ceiling and tokengate's key budget fill blocks rule-based instead of spending past them. See [[ai-pipeline]], [[decisions/index|the ADRs]] and [app/Services/AI/AnalysisService.php](app/Services/AI/AnalysisService.php).
- **One casual English voice.** All UI/vibes/copy speak plain, warm English; domain words (pace, splits, HR) stay as-is, running-speak. Rules in [[voice-and-tone]].
- **Two grounds, the device's by default.** A `data-theme` attribute on `<html>` (never a `.dark` class) switches a ground-reactive semantic layer over a fixed named palette; with nothing stored the ground follows `prefers-color-scheme`, and an explicit light or dark is reachable from Settings. Tokens in [[design-tokens]].
- **Metering survives app resets.** A separate `analytics` DB connection holds token-usage/metering so it outlives `migrate:fresh`. See [config/database.php](config/database.php).
- **Homelab runtime.** FrankenPHP + Octane behind a Cloudflare tunnel; deploys via GitHub Actions. Dev mirrors prod via Sail.

## Major subsystems

Backend logic is split by domain under `app/Services/`:

- **Ingestion** — Strava sync → detail/streams/weather fetch → metrics → run cards + story, all idempotent and transactional. Entry: [app/Services/Run/Ingest/ActivityPipeline.php](app/Services/Run/Ingest/ActivityPipeline.php); Strava access via [app/Services/Strava/StravaClient.php](app/Services/Strava/StravaClient.php) (circuit breaker + per-client rate limit). See [[run-ingest-pipeline]]; metrics in [[stream-analysis]] + [[training-load-metrics]]; Strava resilience in [[strava-client]].
- **AI narration** — one narrator per analysis type → queued job → an [Analysis](app/Models/AI/Analysis.php) row (pending/queued/processing/done/failed). Orchestrated by [app/Services/AI/AnalysisService.php](app/Services/AI/AnalysisService.php). See [[ai-pipeline]]; prompt-context + the rule-based filler in [[ai-narration-internals]].
- **Gamification** — milestones, personal records, card rarities, streak tracking, and the daily [[vibe-and-mood]] that drives Temari's tone. Under `app/Services/Gamification/` and `app/Services/Run/Story/`.
- **Plan and coaching** — the season, the weekly plan and what it prescribes, how each day is graded, and the race model. Under `app/Services/Run/Plan/` (the periodizer in [Periodizer](app/Services/Run/Plan/Periodizer.php), season anchoring in [SeasonService](app/Services/Run/Plan/SeasonService.php), compliance and intent grading in [ComplianceScorer](app/Services/Run/Plan/ComplianceScorer.php) and [SessionIntentJudge](app/Services/Run/Plan/SessionIntentJudge.php), the readiness clamp in [ReadinessClamp](app/Services/Run/Plan/ReadinessClamp.php), and the race goal and projection around [RaceGoalService](app/Services/Run/Plan/RaceGoalService.php)), with the supported race time read by [VdotEstimator](app/Services/Run/Metrics/VdotEstimator.php) and the Trends snapshots under `app/Services/Run/Trend/`. See [[plan-periodizer]], [[coaching-evidence]], [[race-projection]] and [[trends]]; the Plan row of the [[decisions/index|decisions index]] carries the ADRs behind it.
- **Notifications** — notifications land in the in-app inbox and, where reachable, also go out over Telegram and web push: post-run and recap narration, race-eve reminders and the race-outcome ask the morning after, time-trial asks, fitness-improved notes, Strava disconnects, and streak-at-risk reminders (`streak:remind` Saturdays 18:00). The morning briefing goes out over Telegram and web push only, and plan-change notices stay in the inbox only. One master switch governs *what* is sent and per-channel mutes govern *where*; the demo account is never pushed. Routing lives in [app/Services/Notifications/ChannelRouter.php](app/Services/Notifications/ChannelRouter.php). See [[notification-delivery]] for the delivery path end to end, and [[notification-inbox]] and [[telegram-notifications]] for the user-facing side.
- **Geo / Weather** — best-effort reverse-geocode (Nominatim) and weather snapshot (Open-Meteo) augment each run. Under `app/Services/Geo/` and `app/Services/Weather/`. See [[geo-reverse-geocoding]] + [[weather-integration]].
- **Frontend** — Inertia 3 + React 19 pages in `resources/js/pages/`, rendered by controllers in `app/Http/Controllers/`. See [[frontend-architecture]] for the wiring, [[features/index|Features]] for each screen.

## Data lifecycle (high level)

1. User connects Strava (OAuth). Scheduled `strava:sync` + webhooks pull new activity stubs — see [routes/console.php](routes/console.php).
2. The ingest pipeline fetches detail, computes metrics (HR zones, pace, training load, PRs), reverse-geocodes, attaches weather, and atomically writes the run card + story layer.
3. AI narrators generate per-block narratives as Analysis rows; the daily briefing and weekly recap commands fire once their window closes, and the hourly `ai:self-heal` sweep narrates a closed month from its staged row. See [[scheduler]].
4. Post-ingest corrections: `weather:correct-forecast` (03:15 daily) replaces transient forecast data with settled archive data for runs ingested in the forecast window overlap. See [[weather-integration]].
5. Streak monitoring: `streak:remind` (Saturday 18:00) nudges users whose live weekly streak is at risk, sending a `StreakReminderNotification` through the same inbox / Telegram / web-push routing. See the streak-reminder feature note.
6. Inertia controllers render React pages that read the activities, cards, records, and Analysis content.

## Where the conventions live

Design tokens, voice & tone, the AI narrator pipeline detail, the 1:1 test convention, and the Sail toolchain live in the `temari` skill (`.claude/skills/temari/`) and in [[design-tokens]] / [[voice-and-tone]]. This knowledge base narrates and links to those — it does not duplicate them.
