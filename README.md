# Temari

**You vs past you.** Temari is a running companion app. It syncs your Strava runs, scores them with real running metrics, and has Temari, a training partner who keeps score, narrate your training back to you. Open source under AGPL-3.0-only.

![The Today screen on the dark ground: today's run against the plan, Temari's take on it, and this week's plan](docs/media/readme/today.png)

**Status:** pre-launch. Milestones ship as GitHub Releases versioned `0.x`; `v1.0.0` marks the public launch.

## What Temari does

Raw running dashboards are cold. Temari keeps an honest run-tracker core (pace, splits, HR zones, training load) and adds a companion on top who competes on your behalf against one opponent only: your own past runs. She's warm, stingy with praise, and willing to say when you're coasting.

<table>
  <tr>
    <td><img src="docs/media/readme/tour.gif" width="300" alt="Opening a run from History on a phone, then scrolling its route map, the comparison against a past run, and Temari's read"></td>
    <td><img src="docs/media/readme/trends-mobile.png" width="300" alt="Trends on a phone: Temari's read on the last few weeks and this week against last week"></td>
  </tr>
</table>

- **Today.** Today's session, the week's plan, and Temari's verdict on your latest run. See [dashboard](docs/features/dashboard.md).
- **A story for every run.** Route map, splits, HR zones, a comparison with a similar past run, Temari's read, and questions you can ask about that run. See [run detail](docs/features/run-detail.md) and [run Q&A](docs/features/run-qa.md).
- **History.** Every run in a feed or a calendar, with weekly snapshots. See [run history](docs/features/run-history.md).
- **Plan and race.** A deterministic periodizer builds the season around your goal race, a readiness clamp eases off when your load says so, and a finish-time projection tracks race day. See [plan](docs/features/plan-periodizer.md) and [race](docs/features/race-projection.md).
- **Trends and profile.** Whether you're getting fitter and at what cost, plus Temari's read on the kind of runner you are. See [trends](docs/features/trends.md) and [profile](docs/features/profile.md).
- **Recaps and nudges.** Weekly and monthly recaps in Temari's voice, delivered to the in-app inbox, Telegram or web push. See [recaps](docs/features/recaps.md) and [inbox](docs/features/notification-inbox.md).

<table>
  <tr>
    <td><img src="docs/media/readme/run-detail.png" alt="Run detail: the run's stats, the gut-check slider and the route map"></td>
    <td><img src="docs/media/readme/history.png" alt="History: the week's runs, each with a one-line story"></td>
  </tr>
  <tr>
    <td><img src="docs/media/readme/plan.png" alt="Plan: the goal race, the season phase and this week's sessions"></td>
    <td><img src="docs/media/readme/profile.png" alt="Profile: Temari's read on the runner and lifetime stats"></td>
  </tr>
</table>

Every screenshot comes from the seeded demo account, so no real athlete data appears here. The full feature map is in [docs/features/index.md](docs/features/index.md).

## How it works

1. **Sync.** A runner connects Strava with OAuth. Webhooks and a scheduled sync pull each new run, and the ingest pipeline ([ActivityPipeline](app/Services/Run/Ingest/ActivityPipeline.php)) fetches its detail and streams, then attaches weather from Open-Meteo and a place name from Nominatim. See [run ingest pipeline](docs/architecture/run-ingest-pipeline.md).
2. **Metrics.** Pace, splits, HR zones, TRIMP, long- and short-term training load and the load balance between them, personal records, and VDOT and threshold estimates. See [training load metrics](docs/architecture/training-load-metrics.md).
3. **Narration.** Each narrated block (the daily briefing, a run's story, recaps, the profile voice) is a queued job that writes one [Analysis](app/Models/AI/Analysis.php) row. Narrators are tool-calling agents that reach the model through an OpenAI-compatible LLM gateway. With no gateway configured, or once an athlete passes the daily cost ceiling, a rule-based filler writes the block instead, so a page never waits on an LLM. See [AI narration pipeline](docs/architecture/ai-pipeline.md) and [LLM calls go through tokengate](docs/decisions/llm-calls-go-through-tokengate.md).
4. **Plan.** The weekly plan comes from a deterministic periodizer with no LLM in the loop; narration only explains it. See [plan periodizer](docs/features/plan-periodizer.md).

### Stack

- **Backend:** Laravel 13 on PHP 8.5, served by FrankenPHP and Octane in production; Horizon for queues, the Laravel scheduler, Pulse for monitoring.
- **Frontend:** Inertia 3, React 19, TypeScript and Tailwind v4, built with Vite.
- **Data:** MySQL 9.7 and Redis, with a separate `analytics` schema for metering.
- **LLM:** `openai-php/laravel` pointed at an OpenAI-compatible gateway.
- **Quality:** Pest 5 and Vitest with coverage gates, Larastan at level 9, Pint, Rector, ESLint and Prettier.
- **Runtime:** Docker everywhere, Laravel Sail in development, continuous deploys from `main`. See [deployment](docs/architecture/deployment.md).

### Docs

The knowledge base in [docs/](docs/) explains how and why things work. Start at [docs/DESIGN.md](docs/DESIGN.md), then follow the maps for [architecture](docs/architecture/index.md), [decisions](docs/decisions/index.md) and [features](docs/features/index.md). The design system lives in [docs/design-tokens.md](docs/design-tokens.md), and Temari's voice in [docs/voice-and-tone.md](docs/voice-and-tone.md).

## Contributing

Bug reports, ideas and pull requests are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) covers local setup with Docker, the day-to-day commands, tests and the pull request flow. Report security problems privately as described in [SECURITY.md](SECURITY.md).

## License

Copyright (C) 2026 Nuki Pratama. Licensed under the GNU Affero General Public License v3.0 only (AGPL-3.0-only); see [LICENSE](LICENSE). Code published before the switch to AGPL stays available under MIT to anyone who obtained it under those terms.
