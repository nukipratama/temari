---
title: The card has no narrated flavor
description: The card flavor narration (card_flavor) is retired now that nothing displays it; no run bills a flavor call, and the stored lines and their flags are deleted while their cost history stays.
tags: [decision, ai]
status: accepted
reviewed: 2026-12-14
code_refs:
  - app/Listeners/DispatchPostRunAnalysis.php
  - app/Services/AI/AnalysisType.php
  - database/migrations/2026_12_14_000001_delete_card_flavor_analyses.php
---

# The card has no narrated flavor

**Status:** Accepted (2026-12-14), #2658. Partly supersedes [[a-make-up-is-graded-against-the-moved-session]] and [[narrator-tiers-are-reviewed-config]].

> **One fact below is superseded (noted 2026-12-14):** the share card and its caption print the post-run speech's own `caption` field, written in the same call, and fall back to the speech headline only for a speech without one. There is still no card flavor and no extra call.

## Context

Every ingested run requested a one-line card flavor (`card_flavor`), an LLM call written about the card: its rarity, special move and badges. Its last two readers were the share card's opt-in one-liner and the share sheet's text caption. The owner found the line read as card jargon, and #2657 moved both to the post-run speech headline. After that, no page, share print, notification or push read the flavor text, yet ingest, a make-up, the return job, the early-pass settle and the hourly self-heal still paid for it. Prod logged 46 card-flavor calls in the 60 days before this decision.

## Decision

- **No card flavor, and no replacement line.** The share card and its caption print the speech headline. Nothing requests, settles, self-heals, demo-fills or re-narrates a card flavor, and the `card_flavor` type, its narrator, job, card identity tool, rule-based fill and `fast` tier entry are gone. A manual trigger naming `card_flavor` is refused as an unknown type.
- **The enum case goes, as the season voice's did.** [[the-season-has-no-narrated-read]] set the pattern: keeping a case that nothing writes would leave every exhaustive `match` an arm to maintain for nothing. `KnownAnalysisTypeScope` already hides a row whose type has no case.
- **Stored lines are deleted.** A migration deletes every `card_flavor` row and the `narration` flags on them; their versions and notification deliveries cascade. The text cannot be restored, so `down()` does nothing.
- **Cost history stays.** `ai_token_usages` on the analytics connection keys spend by a free-form `kind` string, not the enum, so the `card_flavor` rows remain and the AI usage report still lists them by kind.

## Consequences

- One LLM call fewer per narrated run, and one fewer self-heal sweep.
- An athlete who flagged a card flavor loses that flag with the line.
- A card still has its rarity, badges and special move; only the narrated line is gone.

## See also

- [[share-card]], [[cards-collection]], [[llm-triggers]], [[the-season-has-no-narrated-read]].
