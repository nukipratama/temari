---
title: Soft cards sit under a colour hero
description: A page opens with a block in the day's effort colour and continues in borderless soft cards, replacing the rule that sections are split by dashed lanes and never carded; lime also marks the progress ring and race day.
tags: [decision, design]
status: accepted
reviewed: 2026-12-23
code_refs:
  - resources/js/components/temari/EffortHero.tsx
  - resources/js/components/temari/RingGauge.tsx
  - resources/js/components/ui/card.tsx
  - resources/js/lib/effort.ts
---

# Soft cards sit under a colour hero

## Context

Pages were a column of sections split by dashed lines, with no card per section and lime kept for the CTA, the active tab and today. Everything sat on the page ground at the same weight, so the owner read the app as flat, and the first screen did not say what kind of day it was.

## Decision

The owner picked the direction, then each state of the hero, from rendered options on both grounds.

- **The hero is the day's effort colour.** [EffortHero](resources/js/components/temari/EffortHero.tsx) is one block holding the gauge, one figure, up to three facts and Temari's line. A hard day is red.
- **Days without a session keep the same shape.** Rest prints the word "rest" on a dark block. Race day is the only lime block and prints the goal time. A missed session is a row inside today's hero, never a hero of its own. No plan shows the week's km with a button; no runs shows no figure at all.
- **Cards are soft.** `Card` has no border and no shadow. On light the page ground is a step darker and the card a step lighter than before, so a card reads by its fill. The dashed edge now means "nothing here yet".
- **Lime also marks progress:** the day ring on a dark block, and race day.

Text on a block is cream or `sky`, never lime: lime on the green block measures 3.9:1. On the amber and lime blocks the rings are dark, since a white ring on amber measures 2.6:1 against the 3:1 a graphic needs.

## Rejected

- **A small colour accent on a neutral hero.** It left the page as flat as before.
- **A red or grey hero for a missed session.** It would lead the day with yesterday.
- **A bordered card per section.** Outlines around everything are what made pages look busy.

## Consequences

- Pages keep their dashed lanes until each is rebuilt; MASTER.md describes the target.
- No card nests inside a card. That rule stands.
