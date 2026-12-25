---
title: Temari is the gauge, not a watermark
description: Temari's two arcs become the day's progress rings at the centre of the hero, and the faint watermark behind heroes and recap cards is removed.
tags: [decision, design]
status: accepted
reviewed: 2026-12-23
code_refs:
  - resources/js/components/temari/RingGauge.tsx
  - resources/js/components/temari/TemariMascot.tsx
---

# Temari is the gauge, not a watermark

Supersedes [[mascot-watermark-replaces-the-corner-peek]].

## Context

The watermark put Temari behind text on every hero and recap card. On Race, six text elements ran over it. It also carried no information, so the app's one character was decoration.

## Decision

- **The rings are Temari's arcs.** [RingGauge](resources/js/components/temari/RingGauge.tsx) draws today's distance on the outer ring and the week's on the inner one, with the posed face in the middle.
- **An empty ring says why it is empty.** A dotted track means there is nothing to fill, as on a rest day. A solid track means it has not started.
- **The gauge is decorative to assistive tech.** The numbers it draws are always printed beside it.
- **The watermark is gone** from Today, Run, Profile, Race and the recap cards. The 40px tag, the inline and the onboarding uses of the mascot stay.

## Rejected

- **Keep the watermark on pages without a hero.** Two ways to present the same character, one of them behind text.
- **A single ring.** It loses the match with the logo, and the week, which is the more useful of the two on a rest day.

## Consequences

- Profile no longer sends a `mood` prop, and the period mood and goal-gap pose helpers are deleted, since only the watermark read them.
