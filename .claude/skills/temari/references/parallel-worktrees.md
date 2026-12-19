## Parallel worktrees

Running several implementation agents concurrently, each in its own `git worktree`, is safe — setup
pins each worktree's Compose project to `temari-slot<N>`, so every worktree gets its own isolated
`app` container, network and volumes, and none of them can resolve to the main checkout's `temari`
project (`create` also refuses a name that would). `mysql`/`redis`/`mysql_test`/`redis_test` are never
published to the host at all (only reached via `sail artisan tinker` or `docker exec`, e.g.
`docker exec -it temari-shared-mysql mysql -usail -p <schema>`; `sail mysql` works only on a fresh
clone's `local-db` stack), so the only real collision on the main checkout is **fixed host ports**
(`.env.example`'s `APP_PORT`/`VITE_PORT`), which two worktrees would both try to bind off an
unmodified `.env`. No changes needed to `.githooks/pre-commit` — its `docker compose ps` check
already resolves per-cwd correctly.

Worktrees don't each get their own MySQL/Redis, though — see "Shared services" below.

Creation, removal and cleanup are under "Creating and removing worktrees" below. The rest of this
section records the environment invariants that every worktree setup must preserve.

Slot numbering is a formula (`scripts/worktree`), not a fixed table, and `create` picks the slot —
never hand-pick one: `APP_PORT = 7000 + slot*10 + 1`, `VITE_PORT = +2` (main stays 7001/7002, slot 1
is 7011/7012, slot 2 is 7021/7022, and so on), `COMPOSE_PROJECT_NAME = temari-slot<N>`. Every
host-forwarded port stays in the 7000 range; a new forwarded service continues the sequence. Slots are
capped at 3 (`MAX_WORKTREE_SLOTS`); main and CI are slot 0. The cap keeps the shared test Redis's 256
databases collision-free (see "Test Redis follows the same split" below). Setup writes an untracked
`compose.override.yaml` mounting the shared git dir so the gate's changed-file steps work, and joining the shared-services network, brings the shared stack and this worktree's `app` up,
then bootstraps the app: `composer install`, `key:generate`, **both** migration sets, `npm ci` and
`npm run build`. The two installs run only when `composer.lock` / `package-lock.json` no longer match
the sha256 stamp the last successful install left in `vendor/` / `node_modules/`, so `adopt` on a reused
worktree picks up dependency bumps from `main`. A re-run `npm ci` leaves browser-review's tooling alone:
Chromium, Playwright and ffmpeg are baked into the shared `temari/dev` image. Every step is guarded or idempotent, so re-running `scripts/worktree create
<name>` after a failure reuses the existing worktree and resumes setup. `vendor/` is empty when it
starts, so setup uses plain `docker compose exec` for all of it; `./vendor/bin/sail` works for
everything afterwards.

Slot ownership is serialized by a persistent per-slot lock file: `create`, `adopt`, and `prune` hold
it from the stale-owner check through cleanup and ownership transfer; `remove` holds it through
cleanup, Git worktree removal, and reservation release after the existing safety checks. Failed-create
rollback releases a reservation under the same lock after confirming that it still owns the slot.
`scripts/worktree` uses `flock(1)` when available and Perl `Fcntl::flock` otherwise, and reports a clear
error if neither is installed. `tests/scripts/worktree-races.sh` exercises both lock backends when
`flock` is available, using an isolated fake checkout.

### Creating and removing worktrees

Two entry points reach the same `scripts/worktree` commands:

- **Claude Code:** `EnterWorktree name=<slice>` invokes the `WorktreeCreate` hook and
  `ExitWorktree action=remove|keep` invokes `WorktreeRemove`. Both hooks are configured in
  `.claude/settings.json`, are consumed only by Claude Code, and call `scripts/worktree create` /
  `remove`.
- **Plain git:** any `git worktree add` triggers the `.githooks/post-checkout` hook, which runs
  `scripts/worktree adopt` to give the new worktree its own slot. If Docker was down at that moment,
  run `scripts/worktree adopt` inside the worktree yourself.

Manual flow:

- `scripts/worktree create <name> [base]` makes the worktree and its `worktree-<name>` branch from
  `base` and runs the setup described in this file (slot, ports, Compose project, schemas, installs,
  both migration sets, asset build; rolls back on failure). Re-running `create` with the same name,
  or `adopt` on a reused worktree, re-runs setup and refreshes dependencies after `main` bumps a
  lockfile.
- `scripts/worktree remove <path>` deletes the worktree and its `worktree-<name>` branch. It refuses
  while the worktree has uncommitted changes, or while the branch has commits that are on no remote
  or other branch; push the work first, or pass `--force` to discard it. It never deletes a branch
  that `adopt` set up, because `create` did not make that branch. It reads the slot from the
  worktree's `.claude-worktree-slot` file. If that file is gone but a slot lock still names the
  worktree, `remove` and `adopt` both use that lock's slot, and `adopt` writes the file again. A
  half-finished `git worktree remove` that was later repaired by hand leaves a worktree in that state.
- `scripts/worktree info [path]` prints a checkout's slot and ports; never read them from `.env`.
- Setup prints one line per step. Its full output goes to `storage/logs/worktree-setup.log` in the
  worktree, and the last lines are printed when a step fails.

Cleanup:

- A removal through the hooks leaves nothing behind: a measured
  `WorktreeCreate`/`WorktreeRemove` cycle frees the directory, the `worktree-<name>` branch, the git
  worktree registration, the slot lock and the app container, with no `prunable` entry left.
- A worktree dropped with plain `git worktree remove` or `rm -rf` leaves its container, schemas and
  slot lock behind. Run `scripts/worktree prune` in the main checkout: it prunes the git registration
  and reclaims the slot's container, schemas and lock. The next `create`/`adopt` also reclaims any
  abandoned slot it lands on. Git branches are never touched, so delete the stale branch yourself.
- A finished session keeps its slot until it is archived, so when every slot is taken, `create` and
  `adopt` reclaim one whose work has landed. A worktree qualifies only when all of these hold: its
  current branch's merged PR head is exactly its `HEAD` (`gh pr list --state merged`), its tree is
  clean, no process has its working directory inside it (`lsof`), and nothing in it or its git dir
  changed for `RECLAIM_IDLE_MINUTES` (30), ignoring the `index` refresh a read-only `git status`
  makes. Removal then goes through `remove` as usual, which deletes only the generated
  `worktree-<name>` branch, so a feature branch the session switched to stays. Missing `gh` or
  `lsof`, or any error, counts as "keep". When no slot qualifies, the error lists each holder's slot,
  path, branch and the first rule that keeps it, so you can pick one to release.
- An agent or workflow started with `isolation: "worktree"` gets a full slot through `WorktreeCreate`,
  but Claude Code keeps that worktree when the agent finishes and never runs `WorktreeRemove`, even
  when nothing changed (measured). Reclaim frees it only once a PR from its current branch has merged,
  which a `worktree-agent-<id>` branch rarely gets, so whoever spawned the agent runs
  `scripts/worktree remove <path>` once its work is collected.

Inside a worktree-isolated session, run one plain `git -C <worktree> <cmd>` per Bash call: no `&&`
chains, no `$(…)`, no computed `cd`, stacked rebases included. Claude Code refuses a compound git
command it cannot prove stays inside the worktree, and each refusal costs a retry.

### Shared services

Each worktree's own MySQL+Redis was cheap at 2-3 worktrees but doesn't scale: `docker stats` during
a real `pest --parallel` run showed `mysql_test` peaking at 168% CPU / 641MB — a real cost per idle
worktree, not just `app`'s own (dominant, ~300% CPU) load. So `compose.shared-services.yml` (a
separate, pinned-name Compose project: `temari-shared-services`) runs exactly one `mysql`, `redis`,
`mysql-test` and `redis-test`, and every worktree's `app` talks to those instead of its own —
`compose.yaml`'s `mysql`/`redis`/`mysql_test`/`redis_test` are gated behind a `local-db` Compose
profile that a fresh clone enables by default (`.env.example`'s `COMPOSE_PROFILES=local-db`), so a
contributor's `sail up` works without the worktree tooling. `scripts/worktree` setup clears it for a
worktree, and `scripts/worktree shared-main` moves the main checkout onto the shared stack too: it
removes main's own four containers (their `sail-mysql` volume stays until you delete it), clears the
profile, points `.env`/`.env.testing` at the shared services as slot 0 (Redis 0-2, test Redis 0-31,
main's own `temari`/`temari_testing` schemas), joins the shared network through
`compose.override.yaml`, runs both migration sets and `demo:seed`. It is idempotent; run it again if
main's `sail up` reports the `temari-shared-services-net` network missing.

The shared stack stays up once started, because the main checkout uses it too: setup and
`shared-main` start it, slot cleanup starts it when it is stopped, and releasing the last slot no
longer stops it. Starting happens under one `lock-shared-services.lock`. `restart: unless-stopped`
brings it back after a Docker restart; a stack stopped by hand stays down until the next setup,
cleanup or `shared-main`.

Isolation moves from *separate containers* to *separate schema* (MySQL: `temari_slot{N}` /
`temari_slot{N}_analytics`) and *separate logical Redis DB index* (`3*N` for dev's
default/cache/pulse). `migrate:fresh` only ever touches the schema its own connection is bound to,
so one worktree's `migrate:fresh`/paratest run still can't wipe or lock another's — the safety
property worktrees used to get from separate containers now comes from separate schemas instead.
Schema provisioning reuses `docker/mysql/init/01-databases.sh` directly against the shared instance
(same script dev's own `mysql` already runs on a fresh volume).

Tests get the same treatment via **`.env.testing`** (gitignored, bootstrapped from
`.env.testing.example` — same pattern as `.env`/`.env.example`): `phpunit.xml` no longer hardcodes
`DB_HOST`/`DB_DATABASE`/`DB_ANALYTICS_DATABASE`/`REDIS_HOST`, since Laravel swaps in `.env.testing`
whenever `APP_ENV=testing` (which `phpunit.xml` still sets). Each worktree's `.env.testing` points
at the shared test services with `DB_DATABASE=temari_testing_slot{N}`; Laravel's `ParallelTesting`
still appends its own per-worker suffix on top (`_test_{token}`), so the final name
(`temari_testing_slot{N}_test_{token}`) is unique per worktree *and* per paratest worker with no
custom resolver needed. `docker/mysql-test-init.sh`'s grant is already a `` `temari_testing%` ``
wildcard, so paratest self-creates each per-worker schema exactly like before — the one thing that
wildcard doesn't cover is the slot's own *unsuffixed* base schema (previously auto-created by
`mysql_test`'s `MYSQL_DATABASE` env var at container boot, which the shared instance has no
per-slot equivalent of), so `scripts/worktree` setup creates that one explicitly.

Test Redis follows the same split: `.env.testing`'s `REDIS_DB` holds the slot base `slot*32` (slot 0 =
main and CI, whose `.env.testing` keeps the example's `REDIS_DB=0`), and `tests/TestCase.php` gives paratest worker
`TEST_TOKEN` default DB `base + 2*token` and cache DB one above it. Slots 0-3 times tokens 0-15 use
DBs 0-127 of the 256, disjoint by construction; a token of 16 or more, a base that is not
`0/32/64/96`, or a non-integer value fails loudly. The test case also refuses any Redis host other than `redis_test`,
`temari-shared-redis-test` or `127.0.0.1` (CI), so a checkout without `.env.testing` cannot flush dev
Redis. `scripts/worktree remove` flushes all 32 indices a slot owns.

`vendor/`/`node_modules` stay per-worktree, unchanged — see below, this was deliberately not
folded into the consolidation.

**The Compose gotcha that bit this once, so it doesn't again.** `compose.shared-services.yml` has a
pinned `name:`, but Compose *also* tracks the invoking directory as part of a project's identity
(its `working_dir` label). A worktree calling `docker compose up` from its own directory looks like
a config change to Compose even though the file content is identical — Compose then **recreates**
the containers to match, and since `mysql-test`/`redis-test` are tmpfs, that recreate silently
wipes every other worktree's test schema. Measured directly: benchmarking 3 concurrent worktrees
lost 2 of 3 test schemas mid-run this way. Every call against `compose.shared-services.yml` in
`scripts/worktree` (its `shared()` helpers and `shared_services_up`) pins `--project-directory` to the
main checkout (stable across every worktree) specifically to prevent this — **any new call against
that file must pin it too**, never a bare `docker compose -f compose.shared-services.yml`.

**Both** migration sets matters. `analytics` is a second connection with its own migration path, so
a plain `artisan migrate` does not touch it — the script also runs
`migrate --database=analytics --path=database/migrations/analytics`. Without it `strava_sync_logs`
and `ai_token_usages` are missing and `/pulse` + `/devtools/narration` 500. This lived only in the script's
printed next-steps until #614, which is exactly why every worktree skipped it.

Composer's and npm's **download caches** are shared across worktrees via fixed-name volumes
(`temari_composer_cache`/`temari_npm_cache` in `compose.yaml`) — only `vendor/`/`node_modules`
themselves stay per-worktree (each must reflect that branch's own lockfile), so the second+
worktree's install just replays from cache instead of re-downloading over the network.
`scripts/worktree` setup chowns all three cache-type volumes (`node_modules` included) to `www-data`
right after bringing the stack up, since they're created root-owned on first boot and the container
always runs as `www-data` — no manual fix needed.

**Throughput, rule of thumb.** `docker stats` during a real `pest --parallel` run showed `app`
dominates resource use regardless of the shared-services consolidation (peak ~300% CPU; `mysql_test`
was a distant second at 168%, everything else negligible) — so CPU is the throughput ceiling. Memory
has a floor: one `tsc` peaks at about 0.55 GB RSS, and one lean gate measured about +1.1 GB over an
idle baseline of about 1.8 GB, so the 5.8 GiB Docker VM fits the two gates the queue allows (an
unbounded Vitest run in the old gate took 4.2 GB alone). That is
why full-suite runs are CI's: the gate runs only cheap checks and at most two gates run at once across
all checkouts (the gate queue in [docs/architecture/toolchain-gate-and-ci.md](../../../../docs/architecture/toolchain-gate-and-ci.md)), and a full local `pest --parallel` (including `check:full` —
rector, coverage and the Vite build) is a rare opt-in, **one** worktree at a time. Sharing
MySQL/Redis mainly buys back memory/container overhead for idle worktrees, not CPU headroom during
genuinely concurrent heavy test runs.

**Git hooks are shared, not per-worktree.** `core.hooksPath` lives in the common `.git/config` that
linked worktrees inherit, so every worktree runs the *main checkout's* `.githooks/` at whatever
version that checkout has on disk. A hook edited on a worktree branch is not exercised by that
worktree's commits — invoke the script directly to test it. (If the stored value is absolute, it
pins every worktree to the main checkout; `composer install` re-sets it relative.)

**`commit-msg` has no merge-commit exemption, on purpose**; see the merge-message rule in
[CLAUDE.md](../../../../CLAUDE.md).

**One fresh-worktree gotcha**, not concurrency-specific: if several worktrees cold-install at the
same moment, one can occasionally fail mid-extraction on a transient bind-mount visibility race —
just re-run `scripts/worktree create <name>`, which resumes rather than redoing. (The old
`MissingAppKeyException` gotcha is gone: the script generates the key itself, and only when `APP_KEY`
is unset, so a re-run never rotates it out from under a live session.)

The Docker image (`temari/dev`) and its build cache are shared across worktrees on purpose (plain
local tag, not project-scoped) — only pass `--build` again if a worktree's slice actually touches
`Dockerfile`/PHP extensions, so two worktrees don't race an in-flight rebuild.

**Slices that build on each other** ship as a stack; see [stacked-prs.md](stacked-prs.md) for how worktrees
and stacks combine.
