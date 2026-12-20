---
title: Local gate vs. CI
description: What composer gate / check:full run locally, what pre-commit runs, and what CI runs — and why they differ
tags: [architecture, toolchain]
status: living
reviewed: 2026-10-09
code_refs:
  - scripts/gate.sh
  - .githooks/pre-commit
  - .github/workflows/ci.yml
  - .github/workflows/release-deploy.yml
  - .github/workflows/ci-backend.yml
  - .github/workflows/ci-frontend.yml
  - .github/workflows/ci-repo.yml
  - .github/workflows/ci-supply.yml
  - .github/workflows/ci-image.yml
  - composer.json
---

# Local gate vs. CI

Three layers, each catching a different class of problem at the point it's cheapest to fix.

## Pre-commit: formatting + cheap static analysis

[.githooks/pre-commit](../../.githooks/pre-commit) runs on every commit (not on `main`, which it
blocks outright): a gitleaks secret scan on all staged files, then — only when PHP or TS files are
staged — Rector (applying its fixes to the staged `app/` and `tests/` PHP), Pint, full-project
PHPStan, and ESLint/Prettier on the staged TS. These are fast enough to pay for every commit and give
the tightest feedback loop. A full-tree Rector pass was the slowest single step the hook ever carried,
so it stays in `check:full`; the gate keeps
its scoped dry run as the check. Each language branch is one `sail exec`, because the container
round-trip (~1.1 s) was the largest line item. PHPStan and ESLint stay full-tree: a scoped PHPStan run
cannot reuse the whole-project result cache (1.5 s warm across the tree against 5.0 s for one file),
and scoping ESLint once let two lint errors reach `main`. ESLint's rules are type-aware since
[[2026-12-19-typescript-7]], so an uncached full-tree run costs about 27 s; the hook passes `--cache --cache-strategy content`
(cache in `node_modules/.cache/eslint/`), which brings a repeat run to about 3 s. The cache can miss
a type change in one file that breaks a rule in another, unchanged file; CI's uncached `lint` catches
that before merge.

## `composer gate`: the fast pre-push gate

[scripts/gate.sh](../../scripts/gate.sh) (wired as `composer gate` / `composer check:full` in
[composer.json](../../composer.json)) is a shared script with two modes:

- **fast** (`composer gate`, `sh scripts/gate.sh`): config clear, a check that `node_modules` satisfies `package.json` and `vendor/` matches `composer.lock`, TS-enum drift check, the doc-citation
  and `{@see}` guards, the design-token palette guard, the structural Pest + Vitest suites, `tsc`,
  Rector `--dry-run` scoped to files changed since the merge-base, Vitest `--changed`, then only the
  Pest tests paired with changed files ([scripts/changed-tests.sh](../../scripts/changed-tests.sh):
  `{Name}Test.php` for each changed class, plus changed tests). A change to a props-emitting path or
  `tests/fixtures/inertia-*` also runs the page-props snapshot tests, `DemoSeedCommandTest` with Pest
  and `inertia.test.ts` with Vitest; a page edit runs `inertia.test.ts` alone. It runs only cheap checks; anything
  shaped like a whole suite is CI's. Vitest `--changed` runs with 3 workers and only when it selects
  at most 40 test files: a change to a widely imported module selects most of the suite, so the step
  passes with a note that CI runs them. After `config:clear` and the dependency check, every step runs in parallel, so the wall
  time is the slowest step's rather than their sum. The structural Pest suite runs `--parallel
  --processes=3`, so its workers take `TEST_TOKEN` 1-3 and their own Redis databases, because every
  test's setup flushes its token's databases and would wipe keys mid-test in the changed-file Pest
  run, which runs serially as token 0. That run stays serial because paratest accepts one path, not
  the paired file list.
- **queue**: every checkout's gate shares the Docker VM, and one gate with an unbounded Vitest run
  measured 4.2 GB and about 520% CPU, enough to time out tests in any other gate running alongside. So
  each gate first takes a permit: two `flock` files in the composer-cache volume
  (`temari_composer_cache`, mounted by every checkout's `app`). A fast gate takes one permit and full
  mode takes both. A queued gate prints who holds the permits, and gives up after 5 minutes with
  `GATE: BUSY` and the holders, so a Bash call never times out mid-queue. Pre-commit and ad-hoc Pest
  or Vitest runs do not queue.
  A failing `config:clear` or dependency check stops the gate; any other failing step doesn't stop the rest. Each step's output goes to `storage/logs/gate.log`, and every
  failed step prints its last 40 lines before the final `GATE:` line, which names all of them.
- **full** (`composer check:full`, `sh scripts/gate.sh --full`): everything fast mode runs, plus
  Pint/PHPStan/full-tree Rector (all in `--test`/dry-run form), ESLint/Prettier `--check`, the full
  Pest suite in parallel (no backend coverage; that is CI's), the migration-safety check against the
  merge-base, Vitest coverage, the asset
  build, and the bundle-chunk budget check. This reproduces what CI runs, opt-in and slow — for when
  the fast gate isn't enough confidence before a push. Its whole-tree Rector, Vitest and Pest runs
  replace the changed-file steps. The lighter checks run in parallel, then the whole Pest and Vitest
  suites run one after the other, because together they starve the CPU and Vitest's test timeouts trip.

Every changed-file step (Rector, Vitest `--changed`, Pest, and the full gate's migration-safety check)
diffs against one base from [scripts/vitest-changed-base.sh](../../scripts/vitest-changed-base.sh),
so the steps always agree. It takes the first of: `GATE_BASE` (a ref, passed into the container with
`./vendor/bin/sail exec -e GATE_BASE=origin/epic/x app sh scripts/gate.sh`), the PR base `gh` recorded
for the branch in git config (`branch.<name>.gh-merge-base`, read with no network call, used when its
`origin/` ref is fetched), then `origin/main`. A slice that targets an `epic/*` branch therefore gates
only its own changes instead of the whole epic. A `GATE_BASE` that does not resolve fails the gate
rather than falling back to `main`.

## CI: the full gate, plus deploy

[.github/workflows/ci.yml](../../.github/workflows/ci.yml) only orchestrates: `changes` decides
once which contexts run, as `run_*` outputs (a PR from the classified diff, a push runs every
context), and both the context calls and `ci-gate` read those same flags. It calls one reusable
workflow per context, so the PR checks list reads `<context> / <check>`. [ci-backend.yml](../../.github/workflows/ci-backend.yml) (`tests`,
`coverage`, `static analysis`, `migration-guard`, `structure`) and
[ci-frontend.yml](../../.github/workflows/ci-frontend.yml) (`tests`, `coverage`, `build`,
`static analysis`) run each suite; [ci-repo.yml](../../.github/workflows/ci-repo.yml) runs `lint`
(actionlint), `doc-citations` and `worktree-races`; [ci-supply.yml](../../.github/workflows/ci-supply.yml)
runs `secrets` (gitleaks) and `dependency-review`; [ci-image.yml](../../.github/workflows/ci-image.yml)
runs `build`, the prod image. None shell out to `gate.sh`, so every check gets its own cache and
log. **CI is the authoritative full gate** — a green `composer gate` locally is a fast pre-push
signal, not a substitute for CI passing. On `push` to `main`, a successful CI run triggers
[release-deploy.yml](../../.github/workflows/release-deploy.yml), which rolls the built image; see [[deployment]]
for that half.

The backend suite runs four parallel shards and the frontend suite three, on PRs and main pushes. A suite's shard count is its `matrix.shard` list alone: `--shard` reads `strategy.job-total`, and shard jobs take GitHub's default matrix names (`tests (1)`), since a templated name shows unrendered when the job is skipped. Every context workflow needs only `changes`, so nothing waits on another context. Backend shards start MySQL with a backgrounded `docker run` right after checkout and wait for it just before the tests, so its pull and init overlap PHP setup. PR shards collect coverage;
each suite's `coverage` job merges the whole-suite totals after its shards and applies the configured
thresholds exactly once. The frontend `build` (asset build and chunk check) runs beside the shards on
both events. Main-push shards skip instrumentation and the merge is skipped,
because the change was already coverage-gated before merge. Each side's single static-analysis job runs its tools in
sequence (Pint, PHPStan and Rector; TypeScript, ESLint and Prettier) and then that side's 1:1
structure check and source guard (`{@see}` references; the raw-palette guard), so the structure
checks run once per run instead of once per shard; it is one job per side because both finish well
before the backend shards, so a per-tool matrix would only add jobs. When a PR changes only files the
DB-free structure tests read, `ci-backend.yml` runs with `full: false` and only its `structure` job.
`ci-gate` checks nothing out: it requires each changed context workflow as a unit, every job inside it
included. A missing, cancelled or failed shard therefore reds the gate — see
[[sharded-pr-coverage]]. A newer push to
the same ref, `main` included, cancels the older run whole instead, and its `ci-gate` skips; see
[[deployment]] under "Superseded main runs".

PR frontend shards run Vitest in a shuffled order seeded with the workflow run id, and echo the seed
first in the step log (`Vitest shuffle seed: <id>`), so an order-dependent test goes red on the PR instead of
on a later unlucky run. Reproduce a red shard locally with
`./vendor/bin/sail npx vitest run --sequence.shuffle --sequence.seed=<id>` (add `--shard=<n>/3` to
match one shard); a red PR shard writes that exact command to its job summary. A re-run keeps the run id and
so the order, so only a new push reshuffles. The merge-reports coverage job and main-push shards stay in file order.

PR backend shards do the same with Pest's `--order-by=random --random-order-seed=<run id>`, echo
`Pest random order seed: <id>`, and a red shard writes its reproduce command to the job summary.
Sharding stays stable under it: Pest lists and partitions the test files before PHPUnit sorts them, and
every shard gets the same seed. Main-push shards stay in file order.

See also: [[deployment]].
