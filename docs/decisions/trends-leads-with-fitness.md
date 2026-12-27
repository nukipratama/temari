---
title: Trends leads with fitness
description: Trends opens on the supported time over the race's season, folds long-term load and the load balance into one card, and falls back to the load hero without a race season.
tags: [decision, design, trends]
status: accepted
reviewed: 2026-12-27
code_refs:
  - resources/js/pages/Trends.tsx
  - resources/js/components/trends/TrendsHero.tsx
  - resources/js/components/trends/panels/SupportedPanel.tsx
  - resources/js/components/trends/panels/FitnessPanel.tsx
  - resources/js/components/trends/LoadBalanceCard.tsx
---

# Trends leads with fitness

Supersedes the hero and load balance points of [[trends-leads-with-long-term-load]], and its placement of the supported time. The dark block, the records and the race line stand.

## Context

The page asks "am I getting fitter, and at what cost?" and opened on the cost. In a taper long-term load falls while the athlete gets faster, so the first line on the page pointed the wrong way, and the answer sat in a closed row at the bottom. The load hero's "+7 since sep" also compared with wherever the visible range began, so it could read as a gain in the middle of a long fall.

## Decision

The owner picked this from three clickable options on both grounds.

- **The hero is the supported time** at the race's distance, over the season: the time now, the change since the season began, the gap to the target, and Temari's line.
- **Load is one card.** "training load 77: fresh", with its distance from the peak when the balance is fresh. The load line, the signed balance, the strip and the week's tiles open on a tap.
- **Load stays the hero without a season to show**: no race, no supported time, or fewer than two days of history. The load balance is then its own row.
- **The load hero measures from the peak** ("43 below your nov 15 peak"), a fixed point that does not move with the range chips.

## Rejected

- **Load leads, with fitness open right under it.** The page got longer, and a taper still opened on a falling line.
- **One hero with a fitness / load switch.** Load was hidden until switched, and the page gained a control.

## Consequences

- The hero's subject depends on having a race. An athlete who sets their first race keeps the load hero until two days of history exist.
- A step on the supported line is labelled with its time. The effort it rests on is in the scrub tooltip.
