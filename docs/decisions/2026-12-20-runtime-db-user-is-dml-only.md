---
title: The runtime database user holds DML only
description: Every app container connects as a user with SELECT, INSERT, UPDATE and DELETE on both schemas, while the deploy's migrations run as temari_migrate through a one-off migrator service, and restores run as root.
tags: [decision, infra]
status: accepted
reviewed: 2026-12-20
code_refs:
  - docker/mysql/init/01-databases.sh
  - scripts/deploy/ensure-migrate-user.sh
  - scripts/restore-db.sh
  - compose.prod.yaml
  - .github/workflows/release-deploy.yml
  - tests/Unit/Architecture/RuntimeCodeRunsNoDdlTest.php
---

# The runtime database user holds DML only

**Status:** Accepted (2026-12-20). Decided in #2163, from the 2026-10-17 audit.

## Context

The app user held `ALL PRIVILEGES` on the default and `analytics` schemas, and `app`, `horizon`, `scheduler` and `pulse` all connect as it. Only the deploy's two migrate steps and a restore need to create, alter or drop tables. Any runtime bug or injected statement could do the same.

## Decision

1. **The runtime user gets `SELECT, INSERT, UPDATE, DELETE` and nothing else.** The need was measured, not assumed. `app/`, `routes/` and the demo seeders use no schema builder, raw statement or `TRUNCATE`, and no migration defines a trigger, view or routine whose `DEFINER` would need more. Cache, sessions, queue, locks and schedule mutexes live in Redis in prod. The full suite (9256 tests) passed with every MySQL connection made as a DML-only user. The app was then run locally as that user, with prod's drivers: a demo-login sweep of every page, Horizon draining jobs, `pulse:check` and `pulse:work` writing aggregates, `/ready` and `/up`, 17 scheduled commands including `queue:prune-failed`, `model:prune` and `analytics:prune`, and the deploy's `migrate:status` checks. None was denied. The one exception is `pulse:clear` without `--type`, which truncates and needs `DROP`.
2. **Migrations run as `temari_migrate`, through a `migrator` service.** [ensure-migrate-user.sh](scripts/deploy/ensure-migrate-user.sh) converges the account on every deploy, the way `temari_backup` is converged, with `ALL PRIVILEGES` on both schemas, which is what the app user had. The `migrator` service in [compose.prod.yaml](compose.prod.yaml) swaps in its credentials and runs `php artisan`, so both migration sets keep their connection names. A separate Laravel connection was rejected: analytics migrations name `Schema::connection('analytics')`, so `--database=` alone would not move them to other credentials.
3. **Restores run as root.** [restore-db.sh](scripts/restore-db.sh) drops and recreates tables, so it uses the mysql container's `MYSQL_ROOT_PASSWORD`, as [replay-binlogs.sh](scripts/deploy/replay-binlogs.sh) already did.
4. **The runtime grants are narrowed by hand once and are not converged by the deploy.** A fresh volume gets them from [01-databases.sh](docker/mysql/init/01-databases.sh) whenever `DB_MIGRATE_PASSWORD` is set. Converging them on every deploy was rejected for now: a missed privilege would then break the app on the deploy that introduced it, and re-granting by hand would be undone by the next deploy. Dev and worktree databases keep one full-rights user, so local `migrate` needs no second account.

## Consequences

- An app-level bug or an injected statement can read and write rows but cannot change the schema or empty a table.
- This guards against mistakes in the app, not against code execution inside a container: every app container loads the whole `/opt/temari/.env`, which also holds `DB_MIGRATE_PASSWORD` and `MYSQL_ROOT_PASSWORD`.
- A deploy fails before anything stops when `DB_MIGRATE_PASSWORD` is missing from the host env.
- New runtime code that needs DDL fails [RuntimeCodeRunsNoDdlTest](tests/Unit/Architecture/RuntimeCodeRunsNoDdlTest.php). Owner-run DDL, such as a full `pulse:clear`, goes through `docker compose -f compose.prod.yaml run --rm --no-deps migrator <command>`.
