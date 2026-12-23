---
title: The run page leads with the run
description: The run page opens on a ring of the run's kms and four figures, then past you, the splits and the rating; everything else is one row until tapped, and laps that repeat the splits are dropped.
tags: [decision, design, runs]
status: accepted
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Runs/Show.tsx
  - resources/js/components/run/RunHero.tsx
  - resources/js/components/run/RunRing.tsx
  - resources/js/components/ui/FoldCard.tsx
---

# The run page leads with the run

Supersedes the placement half of [[an-effort-score-is-collected-on-every-run]]: the effort picker no longer sits above the hero.

## Context

The page opened on the effort picker, then drew every section at full height, about 3,000 px on a phone. What an athlete opens a run for (how far, how fast, against last time) sat below a form and beside detail most visits skip.

## Decision

- **The hero is the run.** One arc per km around the route, captioned with where the run happened, then distance, time, pace and heart rate. Past 12 km the ring is unbroken.
- **Then past you, the splits and the rating**, in the open. The rating stays visible because an unrated run is the one thing the page asks for.
- **The rest is a row each**, closed on arrival: Temari's read, vitals and zones, map and weather, ask, and the pacing review on a race or trial day. Each row states a fact, so the closed page still informs.
- **Laps show only when they add something.** Laps that end on every km at the splits' pace are dropped; an interval run keeps them.
- **A link into a closed row opens it**, so Temari's claims still reach the reading they name.

## Rejected

- **Dropping the detail.** Nothing but the repeated laps was removed; load and climb moved from the hero to the vitals.
- **The rating directly under the hero.** It would push the comparison and the splits below a form again.

## Consequences

- Temari's story takes a tap to read; only its headline shows on arrival.
- The map and the question thread load only when their rows are opened.
