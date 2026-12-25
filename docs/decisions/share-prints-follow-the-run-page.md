---
title: Share prints follow the run page
description: Share cards and stickers take the run page's effort colour, ring and Plus Jakarta Sans; rarity shrinks to one word, badges leave the prints, and sharing leads the sheet.
tags: [decision, design, cards]
status: accepted
reviewed: 2026-12-25
code_refs:
  - resources/js/lib/card/palette.ts
  - resources/js/lib/card/styles/parts.ts
  - resources/js/lib/runRing.ts
  - resources/js/components/card/ShareCardModal.tsx
---

# Share prints follow the run page

Supersedes the "mono stays for the share-card prints" clause of [[numbers-are-set-in-plus-jakarta-sans]].

## Context

The UI revamp gave the run page a block in the run's effort colour, a ring of its kms and one sans. The share prints kept the older look: mono labels, Fraunces figures, a lime field whatever the run was, and borders, bands and washes in the rarity's colour. A shared card no longer looked like the page it came from.

## Decision

- **The card takes the run's effort colour** exactly as the run page's hero does. The server sends the effort it already resolved for the hero, so there is no second rule. A race is lime.
- **Four cards:** run (the hero as a card, the default), pass, map and splits. The ring is the run page's own, from shared code, with temari's face inside when the run has no route.
- **Everything is Plus Jakarta Sans** with tabular figures, in lowercase app copy. Temari's line keeps its sentence case.
- **Rarity is one word** in a pill, from uncommon up. It colours nothing, because the day's effort already owns the colour. A new best takes the pill before a rarity does.
- **Badges leave the prints.** They were not in the design, and nothing else shows them.
- **Every sticker carries the full temari mark and name.** Stickers are pasted onto other apps, where the mark alone did not say where the numbers came from.
- **Share is the main button**, with copy and download beside it.

## Rejected

- **Keep the rarity colours as a border.** Two colour systems on one card leave the reader guessing which one means the run was hard.
- **Aliases for the old style names.** A print is drawn on open and never stored, so nothing refers to an old name.

## Consequences

- One embedded font instead of three, so a print's file is lighter to build.
- The prints' hexes are the light-ground tokens, checked by `tests/Unit/Architecture/DesignTokenMirrorsTest.php`.
- Card badges are still stored on `run_cards`, and no screen shows them.
