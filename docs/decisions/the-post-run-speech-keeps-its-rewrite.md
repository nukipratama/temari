---
title: The post-run speech keeps its rewrite
description: A post-run speech rejected again after its one re-ask is kept and logged, not replaced by the rule-based speech.
tags: [decision, ai, run]
status: accepted
reviewed: 2026-12-19
code_refs:
  - app/Services/AI/Narrators/PostRunSpeechNarrator.php
  - app/Services/AI/ChatCallOptions.php
  - app/Services/AI/StructuredChatCaller.php
---

# The post-run speech keeps its rewrite

**Status:** Accepted (2026-12-19), #2721. Partly supersedes [[the-post-run-speech-is-checked-before-it-is-saved]]: its checks and single re-ask stand, but a second rejection no longer falls back to the rule-based speech.

## Context

[[the-post-run-speech-is-checked-before-it-is-saved]] re-asks a speech once, then serves the rule-based speech if the rewrite fails too. #2721 made the caption a 3-4 sentence paragraph and added stricter caption checks: a minimum sentence count, a fragment check, no heart rate, and the rep count and rep pace on an interval run. The fragment check is a word-list heuristic, and it still rejects a few real sentences. Under the old rule, one such false rejection on the rewrite replaced the whole LLM speech, meaning its title, body, claims and caption, with the plain rule-based line.

## Decision

`PostRunSpeechNarrator` passes `keepOnSecondRejection: true` to [ChatCallOptions](app/Services/AI/ChatCallOptions.php), as the weekly and monthly recaps do. A rewrite that fails a check again is stored, and [StructuredChatCaller](app/Services/AI/StructuredChatCaller.php) logs `narrator.ai.rejected_output_kept` with the complaint. This was the owner's call on 2026-12-19.

## Consequences

- The keep covers every check the speech runs, not only the caption's. A rewrite that still quotes a figure no tool returned, or still turns the day's verdict around, is kept as well. The log line is the only signal.
- The speech no longer throws `RejectedOutputException`. `AnalyzeGroupJob` still catches it, so `rule_based_reason = rejected_output` remains possible, but the post-run speech no longer produces it.
- A kept rejection costs nothing more than before: one re-ask, then no further call.
