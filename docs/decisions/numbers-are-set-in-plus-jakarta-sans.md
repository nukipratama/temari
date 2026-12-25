---
title: Numbers are set in Plus Jakarta Sans
description: Every number in the app moves from JetBrains Mono to Plus Jakarta Sans with tabular figures, inside a scale of six text styles; mono stays for code, the wordmark and the share-card prints.
tags: [decision, design]
status: accepted
reviewed: 2026-12-23
code_refs:
  - resources/css/app.css
  - resources/js/lib/cn.ts
---

# Numbers are set in Plus Jakarta Sans

> **Superseded in part (2026-12-25)** by [[share-prints-follow-the-run-page]]: the share-card prints are set in Plus Jakarta Sans too.

## Context

Every number was JetBrains Mono, including digits inside a sans label, which `MonoDigits` wrapped one run at a time. A single row therefore changed face two or three times. The page audit behind the UI revamp counted 26 font, size and weight combinations on Run and 17 on Home, and the owner named "busy" and "nothing leads" as two of the app's four faults.

## Decision

- **Numbers are sans.** Plus Jakarta Sans carries `tabular-nums`, measured at one advance for all ten digits at weights 400, 600 and 800, so columns still line up and a counting number does not jitter.
- **Six text styles.** `.type-hero`, `.type-figure`, `.type-title`, `.type-body` and `.type-label` are sans; `.type-voice` is Fraunces italic and belongs to Temari's lines. New UI picks one of the six.
- **In the app, mono keeps three jobs:** code in the catalogue, the "temari" wordmark, and the [[share-card]] prints, whose layout is drawn around its fixed advance. The operator's Pulse cards keep it too, since they follow Pulse's own look.

## Rejected

- **Keep mono for the big numbers only.** The hero figure is where the change of face showed most.
- **Restyle every page at once.** The older `.text-*` roles stay, already in sans, until the page that uses them is rebuilt.

## Consequences

- `MonoDigits` is deleted, and `Eyebrow` prints its children as they are.
- A number built by hand needs `tabular-nums`, no longer `font-mono`.
