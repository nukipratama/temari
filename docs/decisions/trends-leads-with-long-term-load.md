---
title: Trends leads with long-term load
description: Trends opens on the long-term load line and one figure on a dark block, states each figure once, holds the records two taps from Home, and reduces the race to one line that opens Race.
tags: [decision, design, trends, records]
status: accepted
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Trends.tsx
  - resources/js/components/trends/TrendsHero.tsx
  - resources/js/components/trends/panels/FitnessPanel.tsx
  - resources/js/components/trends/RecordTiles.tsx
  - resources/js/components/trends/RaceLine.tsx
  - resources/js/lib/nav.ts
---

# Trends leads with long-term load

> **Partly superseded, 2026-12-27.** The hero, the load balance row and the supported time's place are now decided by [[trends-leads-with-fitness]].

Supersedes the Trends half (point 5) of [[the-race-page-sets-the-target-beside-supported-time]] and the placement half (point 3) of [[supported-time-history-from-daily-trend-snapshots]].

## Context

Trends showed long-term load twice, the load balance twice, and the race target that Race already shows. Records was three taps from Home, behind Profile. The other tabs already open on one block with one figure.

## Decision

The owner picked this from three rendered options on both grounds.

- **The hero is the load line.** The chart takes the gauge's place, with the value now as the figure, the change since the range began and the best this year beside it, and Temari's line under it. The full read is behind `read more`.
- **The block is dark.** Trends has no single day, so it takes no effort color. Dark now means rest, an empty state, or no single day.
- **Each figure appears once.** The second long-term load figure, the month-ago figure and the closing load balance line are gone. The 1M range still gives the change over a month.
- **The load balance is one row.** It says fresh, steady or heavy and what that means. The three-month strip, the signed number and the week's load, sameness and total cost open on a tap.
- **Records sits in Trends.** The four race distances are tiles that each open their record, and "all 11" opens `/records`, whose back chevron now goes to Trends. Every `/records` link still works.
- **The race is one line** that opens Race. The supported time over the season stays, as a row that opens its chart.

## Rejected

- **Every record listed on Trends itself.** It made the longest page, and nothing led it.
- **A load / records switch.** Every record would be three taps from Home, and none would show until switched.

## Consequences

- The seven records other than the four race distances are three taps from Home.
- Trends no longer reads the race's ambition and support; Race and the narrator still do.
