# Contributing to Temari

Thanks for wanting to help. Temari is a running companion app: it syncs your Strava runs, scores them with real running metrics, and has Temari narrate your training back to you. It is open source under the [GNU Affero General Public License v3.0](LICENSE) (AGPL-3.0-only).

## Contribution terms

By opening a pull request, you agree that:

- your contribution is licensed under AGPL-3.0-only, the same license as Temari;
- you grant Nuki Pratama, Temari's maintainer, a perpetual, worldwide, non-exclusive, royalty-free, irrevocable right to use your contribution and to relicense it under other terms, including proprietary ones;
- you wrote the contribution, or otherwise have the right to submit it under these terms.

## Before you start

- For anything bigger than a small fix, open an issue first so we can agree on the approach.
- Report security problems privately as described in [SECURITY.md](SECURITY.md), never in a public issue or pull request.
- Write UI copy, identifiers and docs in English, following [docs/voice-and-tone.md](docs/voice-and-tone.md) for anything users read.

## Local setup

Everything runs in Docker through [Laravel Sail](https://laravel.com/docs/sail); you need Docker, not a host PHP or Node.

```bash
cp .env.example .env
docker compose up -d
docker compose exec app composer install
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan migrate --database=analytics --path=database/migrations/analytics
./vendor/bin/sail npm ci
./vendor/bin/sail npm run build
```

The app runs at <http://localhost:7001>, and Vite's dev server at port 7002 when you run it. MySQL and Redis are reachable only inside the Compose network (`./vendor/bin/sail mysql`, `./vendor/bin/sail artisan tinker`). Without LLM credentials, narration falls back to rule-based text, so you can work on everything without an API key.

## Day-to-day commands

```bash
./vendor/bin/sail composer run dev        # Vite + queue listener + log watcher
./vendor/bin/sail composer gate           # fast pre-push gate; run it before every push
./vendor/bin/sail composer check:full     # everything CI runs (slow)
./vendor/bin/sail bin pest                # PHP tests
./vendor/bin/sail bin pest --parallel     # PHP tests in parallel
./vendor/bin/sail npm run test            # frontend tests (Vitest)
./vendor/bin/sail npm run test:coverage   # frontend tests with the coverage gate
./vendor/bin/sail bin pint                # format PHP
./vendor/bin/sail bin phpstan analyse     # static analysis
./vendor/bin/sail bin rector --dry-run    # refactor suggestions
```

Pages live in [resources/js/pages/](resources/js/pages/) and components in [resources/js/components/](resources/js/components/). Routes go through Laravel controllers that render Inertia pages.

## Tests

- **PHP:** Pest against a dedicated, ephemeral MySQL and Redis test stack, with a 95% line coverage gate in CI. Coverage measures all of `app/`, service providers included.
- **Frontend:** Vitest with jsdom against the React components, gated at 95% lines and functions and 93% branches. Branches stay below 95 because covering every defensive `?? null` fallback adds tests without adding signal; the floor only stops them sliding.
- **One test per class:** every class file has its own test file, and a structural check enforces it. That check, not the coverage config, is what exempts service providers from needing a test of their own.

What each layer runs (git hooks, `composer gate`, CI) is described in [docs/architecture/toolchain-gate-and-ci.md](docs/architecture/toolchain-gate-and-ci.md).

## Pull requests

1. Branch off `main`; direct pushes to `main` are blocked.
2. Write commit messages as [Conventional Commits](https://www.conventionalcommits.org/) with a scope, for example `fix(plan): keep the long run on Sunday`. A commit-msg hook checks the format.
3. Run `./vendor/bin/sail composer gate` before pushing.
4. Open the pull request with the template filled in, and include screenshots for UI changes on both the light and dark grounds.
5. CI must pass (`ci-gate` is the required check). The maintainer reviews and merges.

## How Temari is built

The knowledge base in [docs/](docs/) explains how and why things work: start at [docs/DESIGN.md](docs/DESIGN.md) and follow the maps for [architecture](docs/architecture/index.md), [decisions](docs/decisions/index.md) and [features](docs/features/index.md). Much of Temari is built with AI pair-programming; [CLAUDE.md](CLAUDE.md) and [.claude/skills/temari/](.claude/skills/temari/) hold the conventions those agents follow, and they double as a style guide for human contributors.
