---
title: Plan leads with the next session, over distance bars
description: The Plan page opens on the next session as a colour hero, and the week becomes bars whose height is distance and whose colour is effort, partly superseding the day-strip decision.
tags: [decision, design, plan]
status: accepted
reviewed: 2026-12-23
code_refs:
  - resources/js/components/plan/DayCell.tsx
  - resources/js/components/plan/WeekStrip.tsx
  - resources/js/components/home/WeekPlanWidget.tsx
---

# Plan leads with the next session, over distance bars

> **Partly superseded (2026-12-24) by [[week-bars-carry-no-status-mark]]:** the status glyph, and the two-tone bar on past days.

> **Partly superseded (2026-12-24) by [[the-plan-hero-is-the-selected-day]]:** the day panel is gone, and the weeks list is folded.

Partly supersedes [[plan-page-leads-with-this-week]], which rejected both a leading session and bars sized by km.

## Context

Six blocks had come to sit above the day strip, so the week the page was meant to lead with was buried under 103 numbers on 3.3 phone screens. The strip printed each day's km twice, asked and ran, without showing how the days compare.

Bars were rejected before because they hide what kind of day it is. That was a fault of one-colour bars: the effort scale now colours them.

## Decision

- **Bars.** [DayCellBody](resources/js/components/plan/DayCell.tsx) draws each day against the week's longest one. What was run is solid; what is planned, or was left over, is faint. Colour is effort, and the status stays a glyph beside the weekday.
- **One km per day.** What was run once the day has passed, what is planned before that.
- **A run on a rest day is a neutral bar**, because the plan gave it no effort.
- **The next session leads.** Plan opens on the same colour hero as Home. The bars ship first; the page is reordered when Plan is rebuilt.

Today's lime ring, the day panel, Move and the weeks list are unchanged.

## Rejected

- **Dots or a labelled day list.** Neither shows how the days compare in size.

## Consequences

- Home and Plan draw the week with the same cell, so a day looks the same on both.
- A bar with a label on it uses the deeper block fill (`EFFORT_BLOCK_CLASS`): cream on the plain green bar measures 3.7:1.
