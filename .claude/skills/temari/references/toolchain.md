## Toolchain (everything in Docker via Sail)

- The Sail service is `app`: `./vendor/bin/sail exec app …`, never `laravel.test`.
- A shared stack stopped by hand stays down. Bring it back from any checkout with `docker compose -f compose.shared-services.yml --project-directory "$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")" up -d --wait`, then `./vendor/bin/sail up -d`; the pinned project directory keeps Compose from recreating the tmpfs test services.

```bash
./vendor/bin/sail up -d                      # start the stack
./vendor/bin/sail pest --group=structure     # fast 1:1 + aggregate structural gate (run first)
./vendor/bin/sail bin pest --filter=Name     # a single test / file while iterating
./vendor/bin/sail npm run test               # frontend (Vitest); `test:coverage` for the 95% gate
./vendor/bin/sail npm run build              # build assets (`npm run dev` for HMR)
./vendor/bin/sail bin pint                    # format PHP (pre-commit also runs phpstan + eslint)
./vendor/bin/sail composer gate              # fast pre-push gate: tests for changed files only; CI runs the full suite
./vendor/bin/sail composer check:full        # reproduce CI locally, opt-in, slow
```

Use the ladder above: start with structure or the
narrowest targeted test, stop at the first failure, and widen only after it passes.
Both modes are [scripts/gate.sh](../../../../scripts/gate.sh). After `config:clear` and the `dependencies` check (`node_modules` satisfies `package.json` and `vendor/` matches `composer.lock`) its steps run in
parallel, except that `--full` runs the whole Pest and Vitest suites one after the other because together they starve the CPU and time out. A failing `config:clear` or `dependencies` stops the gate; any other failing step doesn't stop the rest, and the last line is
`GATE: PASS (<n>s, mode=fast|full)`, `GATE: FAIL at <step>, <step> (<n>s)`, or `GATE: BUSY after <n>s` when every gate permit stayed taken for 5 minutes (at most two gates run across all checkouts; `--full` takes both, and the holders are printed); re-run it then. Vitest `--changed` runs only when it selects at most 40 files, otherwise CI runs them. Step output goes to
`storage/logs/gate.log`; each failed step prints its last 40 lines above the `GATE:` line. Run it unpiped: it prints one line per step, so there is nothing to filter.
Pint/phpstan/eslint run on **pre-commit**; the fast gate runs **scoped rector on changed files**
(`app/`+`tests/` PHP since the merge base, plus uncommitted ones — sub-second warm), and the
full-tree `rector --dry-run` stays in **CI** and `check:full`. CI is the
full gate and is what `main` is protected by; `check:full` runs frontend coverage only, and backend
coverage is CI's (locally `./vendor/bin/sail bin pest --parallel --coverage --min=95`).

**Local Pest runs always execute.** The gate's `pest changed` step runs only the `{Name}Test.php`
files paired with the PHP classes changed since the merge base, plus changed test files
([scripts/changed-tests.sh](../../../../scripts/changed-tests.sh), the same basename pairing as
`EveryClassHasATestTest`); the `structure` group still runs in full. A change to a controller, resource,
`HandleInertiaRequests`, the demo seeders, `resources/js/types/` or the `tests/fixtures/inertia-*`
snapshot also runs the page-props snapshot tests: `DemoSeedCommandTest` in `pest changed` and
`inertia.test.ts` in `vitest changed`; a page under `resources/js/pages/` runs `inertia.test.ts` alone. The whole suite and coverage are
CI's, on free GitHub-hosted runners, so a change that breaks some *other* class's test is caught
there, not locally. There is no test impact analysis: Pest's TIA fell back to whole-suite runs and re-recorded after
lockfile bumps (#1226, #2465), so it stays out (#2464).
DB-free tests that discover classes by scanning `app/` belong in the `structure` group, which pairing
cannot reach.

**When CI's coverage gate goes red** you can reproduce it locally — `pcov` ships in the dev image,
so this is a debugging tool, not a routine step:

```bash
./vendor/bin/sail bin pest --coverage --filter=Name   # ~6s: is MY class covered?
./vendor/bin/sail bin pest --parallel --coverage --min=95   # ~64s: will the gate pass?
```

The filtered run reports 0.0% for everything else, which is expected — read only your own class's row.

Worktrees need **git inside the container** for the gate's changed-file steps (rector, `vitest
--changed`, `pest changed`). `scripts/worktree` setup writes a `compose.override.yaml` that bind-mounts the
shared git dir **at the same absolute path it has on the host**, because a worktree's `.git` file holds
that path. A worktree stack brought up without that override fails the gate at its first changed-file
step (`vitest-changed-base: git cannot read this checkout`). Never use `GIT_DIR`/`GIT_WORK_TREE`
instead: Composer strips them from every script, and container-side git once wrote `core.worktree` into
the host's shared `.git/config`, which broke every host `git` command.

`vitest --changed`'s base is resolved by
[scripts/vitest-changed-base.sh](../../../../scripts/vitest-changed-base.sh), which fails the gate
rather than falling back: a bare `vitest --changed` on a clean checkout selects nothing and passes
having run zero tests.

The same base feeds every changed-file step: `GATE_BASE=<ref>` first, then the PR base `gh` recorded
in `branch.<name>.gh-merge-base`, then `origin/main`. A slice targeting an epic branch sets
`GATE_BASE` through `sail exec -e GATE_BASE=origin/epic/x app sh scripts/gate.sh`, since
`sail composer` forwards no host env.

**Dev commands:**
- After changing a PHP enum exposed to TS: `./vendor/bin/sail artisan typescript:enums` (`--check` mirrors CI).
- Local UI/demo data (deterministic, no LLM tokens, no Strava HTTP): `./vendor/bin/sail artisan demo:seed`. Idempotent, re-run any time to converge. It only upserts the current blueprint set, so purging rows from retired blueprints needs a full reset. Agents can't run `migrate:fresh` (the owner's global Claude Code settings deny it): ask the owner to run `./vendor/bin/sail artisan migrate:fresh` and then `demo:seed`.
