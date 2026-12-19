---
title: The post-run speech keeps a rewrite that only fails on caption style
description: A post-run speech rejected again after its one re-ask is kept and logged when every remaining complaint is caption style; a failed fact or grounding check still serves the rule-based speech.
tags: [decision, ai, run]
status: accepted
reviewed: 2026-12-19
code_refs:
  - app/Services/AI/Narrators/PostRunSpeechNarrator.php
  - app/Services/AI/ChatCallOptions.php
  - app/Services/AI/StructuredChatCaller.php
  - app/Console/Commands/AI/NarrationEvalCommand.php
---

# The post-run speech keeps a rewrite that only fails on caption style

**Status:** Accepted (2026-12-19), #2721. Partly supersedes [[the-post-run-speech-is-checked-before-it-is-saved]]. Its checks and single re-ask stand, but a second rejection made only of caption style complaints no longer falls back to the rule-based speech.

## Context

[[the-post-run-speech-is-checked-before-it-is-saved]] re-asks a speech once. If the rewrite fails too, it serves the rule-based speech instead. #2721 made the caption a 3-4 sentence paragraph and added stricter caption checks. The fragment check is a word-list heuristic, and it still rejects a few real sentences. Under the old rule, one false style rejection on the rewrite replaced the whole LLM speech (title, body, claims and caption) with the plain rule-based line. A fact that is still wrong after the re-ask is a different matter: the rule-based speech is plain, but it is never wrong.

## Decision

The owner decided on 2026-12-19 that a rewrite rejected a second time is kept only when every remaining complaint is a caption style check:

- **Kept:** word count, sentence count, a fragment, a pronoun for the athlete, the number cap, metric jargon, or a heart-rate mention.
- **Falls back:** any fact or grounding check that still fails. That means a figure no tool returned, pacing called even over uneven splits, the day's verdict read the wrong way round (`SpeechFactCheck`), an outcome label or a copied verdict clause (`OutcomeLabels`), or on a rep session a missing rep count or rep pace. The rewrite is then served rule-based, as before.

`PostRunSpeechNarrator` passes a closure as `keepOnSecondRejection` to [ChatCallOptions](app/Services/AI/ChatCallOptions.php), which can now take a bool or a closure. [StructuredChatCaller](app/Services/AI/StructuredChatCaller.php) asks the closure about the re-asked answer:
- **True:** it keeps the answer and logs `narrator.ai.rejected_output_kept` with the complaint.
- **False:** it throws `RejectedOutputException`, and `AnalyzeGroupJob` serves that as rule-based with reason `rejected_output`.

The weekly and monthly recaps still pass `true`.

[NarrationEvalCommand](app/Console/Commands/AI/NarrationEvalCommand.php) listens for that log line during each fixture. A kept rewrite fails the `validators` column, as a thrown rejection does, so `narration:eval` still flags it.

## Consequences

- A false style rejection costs one re-ask and is logged. It no longer costs the whole speech.
- A stored speech can still break a caption style rule. The log line and `narration:eval` are where that shows.
- The pronoun check counts as style, although the owner's list didn't name it. It only words the caption differently, and says nothing wrong about the run.
