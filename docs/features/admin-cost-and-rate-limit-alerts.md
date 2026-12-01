---
title: Admin cost and rate-limit alerts
description: The maintainer-facing Telegram alerts for LLM spend, the shared Strava read budget and never-seen exceptions — two evening digests plus three threshold pushes, each with its own dedupe window.
tags: [feature, notifications]
status: living
reviewed: 2026-09-16
code_refs:
  - app/Services/Ops/MaintainerAlerter.php
  - app/Console/Commands/AI/SpendDigestCommand.php
  - app/Console/Commands/ExceptionDigestCommand.php
  - app/Support/NewExceptionLedger.php
  - app/Http/Controllers/ClientErrorController.php
  - bootstrap/app.php
  - app/Services/AI/AnalysisService.php
  - app/Services/AI/Agent/AgentLoop.php
  - app/Services/Run/Ingest/SyncOrchestrator.php
  - routes/console.php
---

# Admin cost and rate-limit alerts

Everything here goes out through [MaintainerAlerter](../../app/Services/Ops/MaintainerAlerter.php),
the one path that pushes to every `is_admin` user's Telegram chat and no-ops when no bot token is
configured. It bypasses `ChannelRouter` and the channel mutes on purpose
([[telegram-notifications]]): these are operational, not product.

## The five surfaces

| Alert | Fires from | Dedupe |
|---|---|---|
| Evening spend digest | [SpendDigestCommand](../../app/Console/Commands/AI/SpendDigestCommand.php), scheduled daily at 21:00 in [routes/console.php](../../routes/console.php) | None needed — the scheduler runs it once |
| Evening new-exception digest | [ExceptionDigestCommand](../../app/Console/Commands/ExceptionDigestCommand.php), scheduled daily at 21:00 in [routes/console.php](../../routes/console.php); silent on a day with nothing new | A fingerprint is listed once per 30-day seen window ([NewExceptionLedger](../../app/Support/NewExceptionLedger.php)) |
| Per-athlete ceiling trip | [`NarrationGate::ceilingExceeded()`](../../app/Services/AI/NarrationGate.php) | `Cache::add` on a date-and-athlete key: once per athlete per day, not once per gated dispatch |
| tokengate key budget spent | [`AgentLoop::createResponse()`](../../app/Services/AI/Agent/AgentLoop.php), on the refusal that trips [GatewayBudgetPause](../../app/Services/AI/GatewayBudgetPause.php) ([[gateway-budget-is-the-app-wide-cap]]) | Once per trip, since only the call that trips the pause sends it; a `Cache::add` on one global key with a 1h cooldown backs that up |
| Strava 15-minute budget under 10% | [`SyncOrchestrator::logSync()`](../../app/Services/Run/Ingest/SyncOrchestrator.php) | `Cache::add` on a **global** key naming the quarter-hour window: once per window, and the next window may warn again |

Every threshold and every dedupe key lives inside the alerter, so a call site hands it one number
and never decides whether that number is worth a push. The budget alert is the exception: the pause
decides it once per trip, the alerter's cooldown only backs that up, and the pause-transition push
stays silent for it. Its 80% early warning
comes from homeward, which watches the key, not from temari. A cache error on a cooldown key sends the
alert anyway.

## Why the Strava key is global

Strava meters per **client application**, not per athlete
([[strava-circuit-breaker-rate-limit]]) — the same reason `StravaClient` keys its rate-limit
buckets globally rather than by `user_id`. A per-athlete dedupe key would fire one push per
syncing athlete for a single shared exhaustion, which is the loudest possible way to say one thing.
The budget read is `StravaClient::rateLimitRemaining()`, the live limiter, not the
`rate_limit_15min_remaining` column on the sync log: that column is only written on a successful
sync, and an errored sync is often exactly the moment the budget is gone.

## What the digest contains

Today's calls, tokens and cost per athlete, heaviest first, each with the headroom left against
the per-athlete ceiling, plus the app-wide total. The total has no ceiling beside it: the app-wide
budget lives in tokengate ([[gateway-budget-is-the-app-wide-cap]]). Cost is the stored `cost_usd`
the gateway reported per call ([[llm-cost-comes-from-the-gateway]]) — the same column the
per-athlete ceiling sums through `TokenUsageQuery::dailyCost()` ([[cost-ceiling-degrades-to-rule-based]]),
so the digest can never disagree with the gate about what a day cost. A closing "yesterday, final" line gives the previous day's complete spend,
covering the 21:00-24:00 hours after yesterday's digest went out. Rows whose athlete has been erased carry a null `user_id`; they count in the
app-wide total and get no per-athlete line.

The figures themselves only exist in the Telegram message. This is a public repo: nothing that
carries real spend or athlete identifiers belongs in it.

## The new-exception digest

Everything above is a known condition. An unexpected error used to be pull-only: the daily log,
stderr, and Pulse's Exceptions card, which trims after 7 days. Now every reported server exception
(the `report()` callback in [bootstrap/app.php](../../bootstrap/app.php)) and every browser
error posted to [ClientErrorController](../../app/Http/Controllers/ClientErrorController.php)
is fingerprinted:

- **Server:** the exception class plus the first `file:line` outside `vendor/`, so a library error (a `QueryException`, an HTTP client error) is told apart by the app code that reached it.
- **Browser:** a hash of the message plus the first stack frame under `/build/assets/`, the app's
  own bundle. The frame's origin and query string are dropped, and a stack with no such frame gets
  the fixed label `unknown frame`, so a page URL or other caller text never becomes a label.

The first sighting in 30 days queues the fingerprint. Repeats raise its count until the next
digest, skipping the count rather than waiting when the ledger lock is busy. At 21:00 [`MaintainerAlerter::exceptionDigest()`](../../app/Services/Ops/MaintainerAlerter.php)
sends one message: a line per fingerprint with its first-seen time and count, folded to
"and N more" past 25 lines so it stays under Telegram's message limit.

The message carries locations only: no exception message, no user id, no request URL. Fingerprints
wait in three queues, listed in this order: server exceptions (capped at 100), browser errors from
signed-in sessions (100), and browser errors from guests (10). The browser endpoint is public and
only IP-throttled, so a guest flood fills only its own small queue and can never crowd out a server
exception. Anything past a cap is picked up after the next digest clears the queues.

## See also

[[telegram-notifications]] · [[cost-ceiling-degrades-to-rule-based]] ·
[[gateway-budget-is-the-app-wide-cap]] · [[strava-circuit-breaker-rate-limit]] ·
[[llm-triggers]]
