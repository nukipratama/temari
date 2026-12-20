---
title: Always-called reads are handed over, optional reads stay tools
description: A narrator hands the tool reads nearly every run calls over in its context, so most runs need one model request; reads a run only sometimes needs stay tools.
tags: [decision, ai]
status: accepted
reviewed: 2026-12-20
code_refs:
  - app/Services/AI/Agent/AgentToolbox.php
  - app/Services/AI/Narrators/PostRunSpeechNarrator.php
  - app/Services/AI/Narrators/BriefingMascotVoiceNarrator.php
  - app/Services/AI/Narrators/ProfileVoiceNarrator.php
  - app/Services/AI/Narrators/WeeklyRecapNarrator.php
  - app/Services/AI/Narrators/TrendReadNarrator.php
  - app/Console/Commands/AI/NarrationEvalFixtures.php
---

# Always-called reads are handed over, optional reads stay tools

**Status:** Accepted (2026-12-20), #1385. Partly supersedes the context of [[narration-agents-on-openai-php]], where every number reached the model through a tool it chose to call.

## Context

Prod usage over the 14 days to 2026-12-20 showed every narrator kind averaging 2.0 to 2.4 steps a run. Step one called tools and step two wrote, and several tools ran in every single run of their kind. The prompt cache covered only 21-66% of prompt tokens, so the second step's resend was only partly free, and each run paid a whole model round trip of latency to fetch reads it always fetched.

## Decision

- **A read nearly every run calls is handed over.** The narrator calls the tool itself and puts its reading in the context under the tool's name, exactly as a tool call would return it, nulls dropped ([AgentToolbox::readings()](app/Services/AI/Agent/AgentToolbox.php)). The tool classes stay the payload builders, so a handed-over reading and a called one cannot drift.
- **A read a run only sometimes needs stays a tool.** Handing it over would bill its tokens on every run to save a step on some.
- **Per kind, from the 2026-12-20 measurement:**
  - `weekly_recap` and `trend_read` hand every read over and keep no tools, so each run is one request.
  - `briefing_mascot_voice` hands all five reads over and keeps no tools. Its three optional reads ran in about 60% of runs, which would still force a second step in most runs.
  - `profile_voice` hands four reads over and keeps `get_training_paces` (called in a quarter of runs) as a tool.
  - `post_run_speech` hands its six always-called reads over (`get_run_summary`, `get_km_splits`, `get_hr_zones`, `get_weather`, `get_effort_context`, `get_recent_baseline`) and keeps the other eight as tools.
  - `monthly_recap` and `run_question` had no runs to measure and are unchanged. `card_flavor` appeared in the measurement window but was retired on 2026-12-14 ([[the-card-has-no-narrated-flavor]]).
- **Checks read the same facts.** The post-run speech's fact check still re-reads every tool, handed over or not, and `narration:eval`'s evidence holds the context's readings under their tool names beside the tools' outputs.

## Consequences

- A narrator with no tools left issues one request, so it no longer declares a step budget. The trend read's `maxSteps: 8` is gone.
- The prompts say which reads are already in the context and name the tools that remain. A prompt that still told the model to fetch a handed-over read would cost a wasted tool step.
- A handed-over read is billed on every run. That costs nothing extra for the reads every run called, and the briefing now pays for its three 60% reads on the runs that would have skipped them, in exchange for dropping the second step.
- Steps per run should fall toward 1 for the fully handed-over kinds. That is a hypothesis until re-measured with the same per-kind 14-day query on #1385.

## See also

- [[ai-narration-internals]] — what each narrator's context carries.
- [[llm-triggers]] — per-narrator tools, handed-over reads and step budgets.
