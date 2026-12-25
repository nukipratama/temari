<p align="center"><img src="public/favicon.svg" width="72" alt="temari logo"></p>

<h1 align="center">temari</h1>

<p align="center"><b>You vs past you.</b><br>A running app that compares your runs with ones from your own past, and tells you straight.</p>

<p align="center"><picture><source media="(prefers-color-scheme: dark)" srcset="docs/media/readme/hero-dark.webp"><img src="docs/media/readme/hero-light.webp" width="800" alt="Three phones: the week on Today, a 10 km run that beat the same run from 33 days ago, and the plan"></picture></p>

- **Past you shows up.** When you've done a run like this one before, you see both, kilometre by kilometre.
- **The week is planned for you.** Built around your race, and it eases off when your load says so.
- **You see where it's going.** Long-term load, records and a race time your recent runs support.
- **temari says it plainly.** Praise when it's earned, a nudge when you're coasting.

**Status:** pre-launch, released as `0.x`. `v1.0.0` marks the public launch. Every picture here comes from the demo account.

## How it works

1. **Sync.** Connect Strava once; each new run arrives by itself, with weather and a place name added.
2. **Measure.** Pace, splits, heart rate zones, training load, records and fitness estimates. [Training load](docs/architecture/training-load-metrics.md)
3. **Match.** temari looks for a similar run from your own past year, never other runners. [Matching](docs/architecture/past-you-engine.md)
4. **Plan.** A fixed set of training rules builds the week; no AI decides what you run. [Plan](docs/features/plan-periodizer.md)
5. **Tell.** A language model writes the notes from those numbers. Past its daily budget, simple rules write them; with no model set up, they wait. [Narration](docs/architecture/ai-pipeline.md)

## Built with

Laravel 13 and PHP 8.5, Inertia 3, React 19, TypeScript, Tailwind v4, MySQL and Redis, all in Docker. Tested with Pest and Vitest. The why and how live in [docs/](docs/DESIGN.md), with a map of every feature in [docs/features](docs/features/index.md).

## Contributing

Bug reports, ideas and pull requests are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) covers local setup. Report security problems privately, as [SECURITY.md](SECURITY.md) describes.

## License

[AGPL-3.0-only](LICENSE). Copyright (C) 2026 Nuki Pratama.
