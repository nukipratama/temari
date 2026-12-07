---
title: The clamp line is rule-based, with no LLM call
description: An eased day's one-line explanation is built from the clamp's reason codes on every read, replacing the plan_clamp_voice LLM call; the type stays as an enum case and its finished rows stay.
tags: [decision, ai, plan]
status: accepted
reviewed: 2026-12-07
code_refs:
  - app/Services/Run/Plan/ClampVoiceReader.php
  - app/Services/AI/RuleBased/RuleBasedNarrationFiller.php
  - app/Services/AI/AnalysisType.php
  - database/migrations/2026_12_07_000000_delete_unfinished_plan_clamp_voice_analyses.php
---

# The clamp line is rule-based, with no LLM call

**Status:** Accepted (2026-12-07), issue #2608. Supersedes the LLM-narration parts of [[the-clamp-explains-itself]] and the narration half of [[the-eased-session-leads]].

## Context

A 90-day read of production output found every `plan_clamp_voice` line was the same template, "easy today, replacing {session} because you already ran today[ and had a demanding session within 24h]". The model added nothing the clamp's reason codes did not already say, yet the kind carried its own narrator, job, gateway tier, prompt and fingerprint.

## Decision

- **The line is built on every read.** `ClampVoiceReader` resolves the day's `ClampNarrationContext` and `RuleBasedNarrationFiller::planClampVoice()` writes the lowercase one-liner from the replaced session and the reason codes, one clause per code in a fixed order. A day with no clamp has no line and keeps the templated note.
- **No row, job or call.** Nothing requests, stages, self-heals or meters a clamp line. `PlanClampVoiceNarrator`, `AnalyzePlanClampVoiceJob`, `ClampVoiceRequester`, the clamp fingerprint and the `plan_clamp_voice` entry in `config/llm.php` are gone, and the trigger endpoint refuses the type.
- **The enum case stays**, as `run_insight` does: `AnalysisType::jobClass()` throws for it and rows that finished stay readable. A migration deletes the unfinished rows and the `narration` flags on them. The cost history in `ai_token_usages` is kept, and `down()` does nothing.

## Consequences

- One fewer LLM kind and gateway tier; no `plan_clamp_voice` call is metered after deploy.
- A clamped day always has its explanation, including while narration is paused or an athlete is cost-capped.
- The line follows the live reason codes, so it can no longer drift from the decision it explains.
- `RunDoesNotDependOnAiTest` ignores `RuleBasedNarrationFiller`, since the Run namespace now calls its static clamp builder.

## See also

- [[llm-triggers]], [[ai-pipeline]], [[plan-periodizer]].
