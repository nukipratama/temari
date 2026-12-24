---
title: Week bars carry no status mark
description: A day in the week bars shows no status glyph; a past day that was not run is a hollow bar, a run day is one solid bar, and only today is two-tone.
tags: [decision, design, plan]
status: accepted
reviewed: 2026-12-24
code_refs:
  - resources/js/components/plan/DayCell.tsx
  - resources/js/components/plan/WeekStrip.tsx
  - resources/js/components/home/WeekPlanWidget.tsx
---

# Week bars carry no status mark

> **Fact update, 2026-12-24.** The day panel is now the hero, which says missed, skipped or partial in words ([[the-plan-hero-is-the-selected-day]]).

Partly supersedes [[plan-leads-with-the-next-session-over-distance-bars]]: its status glyph beside the weekday, and its two-tone bar on past days.

## Context

Each day carried up to five signals: distance, bar height, solid against faint, colour and a status glyph. The owner found that too much per day. At 320 px the glyph also pushed the weekday past today's outline.

## Decision

- **No glyph.** [DayCellBody](resources/js/components/plan/DayCell.tsx) prints the weekday alone.
- **A past day not run is hollow.** Missed and skipped look the same: a dashed bar at the planned height, with no number.
- **A past day that was run is one solid bar** at what was run, with its distance, even when that was too little to count.
- **Only today is two-tone**, for what is left.
- **The status stays in words** in each day's accessible name on both pages.

## Rejected

- **Numbers on today only**, and **numbers from today on**. Both hide what was run on past days.

## Consequences

- Missed, skipped, cut short and overreached are not told apart by the bars. The day panel on Plan does that.
