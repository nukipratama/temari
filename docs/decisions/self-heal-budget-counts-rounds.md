---
title: The retry budget counts self-heal rounds, not transient queue tries
description: A transient LLM failure's queue retries spend no row attempt, so each ai:self-heal round gets a full set of tries; rethrown failures and dead workers still spend one attempt per try.
tags: [decision, ai]
status: accepted
reviewed: 2026-12-20
code_refs:
  - app/Jobs/AI/AnalyzeBaseJob.php
  - app/Jobs/AI/AnalyzeRowJob.php
  - app/Jobs/AI/AnalyzeGroupJob.php
  - app/Services/AI/AnalysisRowState.php
  - app/Models/AI/Analysis.php
---

# The retry budget counts self-heal rounds, not transient queue tries

**Status:** Accepted (2026-12-20). Refines [[bounded-self-heal-and-dead-letter]] and
[[dispatch-claims-the-row]]: `attempts` no longer bumps on every job run.

## Context

`attempts` bumped once per job run, and the queue's own `TRIES` (3) drew from the same
`Analysis::MAX_SELF_HEAL_ATTEMPTS` (3). A transient upstream failure (a 5xx, a 429, a timeout)
retries 10 s and then 60 s later, so a network blip of about a minute spent the whole budget in
one dispatch. The row then had `attempts` = 3, `Analysis::stalled()` no longer matched it, and
`ai:self-heal` never saw it: the safety net only helped when a worker died before its tries ran
out. On 2026-12-20 two midnight briefings dead-lettered this way during an unstable homelab
network, and the owner re-armed them by hand.

## Decision

- **A dispatch's first try spends an attempt.** So does a re-entry that finds a row not `Queued`:
  a rethrown failure the queue retries finds it `Failed`, and a worker that died mid-run leaves it
  `Processing` (`AnalyzeBaseJob::countsAttempt()`, passed to `AnalysisRowState::markProcessing()`
  and `markGroupProcessing()` as `countsAttempt`).
- **A transient release's retry is free.** `settleFailure()` re-queues the rows before releasing,
  so the retry finds them `Queued` and spends nothing. It releases while a `TRIES` slot remains,
  no longer checking the row budget.
- **The budget stays 3.** It now means the first run plus two hourly `ai:self-heal` rounds for a
  transient outage, about two hours, before a row dead-letters.

## Consequences

- **Enables:** a transient outage shorter than about two hours heals without a person.
- **Keeps:** a genuinely broken block still costs at most 3 billed calls. A swallowed
  `UnavailableException` runs once per round, and a rethrown failure spends an attempt on every try,
  so it dead-letters within one round as before.
- **Costs:** a transient outage can now run up to `TRIES` × 3 = 9 calls before dead-lettering. A
  5xx, 429 or connection failure is normally not billed; a client timeout after the model answered
  can be.
