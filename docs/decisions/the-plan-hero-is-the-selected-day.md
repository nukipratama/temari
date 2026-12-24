---
title: The Plan hero is the selected day
description: Plan opens on one day as a colour hero with its move and skip; tapping a bar switches the hero, and everything that explains the week waits behind one tap.
tags: [decision, design, plan]
status: accepted
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Plan.tsx
  - resources/js/components/plan/DayHero.tsx
  - resources/js/components/plan/WeekView.tsx
  - resources/js/components/plan/SeasonTimeline.tsx
  - resources/js/lib/planHero.ts
---

# The Plan hero is the selected day

Partly supersedes [[plan-page-leads-with-this-week]] (the header, the season band on top, the day panel and the open weeks list) and completes [[plan-leads-with-the-next-session-over-distance-bars]].

## Context

Plan printed 108 numbers over 3.4 phone screens. The next session sat under a race card, a season card and up to six blocks about the week, and its move and skip were behind a "more actions" button.

## Decision

- **The hero is one day.** It opens on the next session, or the day `/plan?day=` asked for. A day picked earlier in the tab comes back, except while today carries advice to rest or ease: then Plan opens on today, and that advice is the hero's line. Tapping a bar switches the hero, in that day's effort colour, with its move and skip on it. There is no second panel under the bars.
- **The hero says the verdict in words**, "missed", "skipped" or "partial", since [[week-bars-carry-no-status-mark]].
- **Three things about the week stay in the open:** its total, one line for the days the plan changed, and the hard-minute bar, only at or over the cap.
- **"Why this week" holds the rest:** hard minutes, week size, tally, forecast gap, the plan's note and next week.
- **The plan's note shows only in a week it changed.** The server says so (`adaptation.changed`), so "on plan" is not printed.
- **Another week uses the same layout**, with the hero on that week's first session.
- **One card holds the race and the season**, under the week. The full list of weeks folds under it.

## Rejected

- **A panel under the bars beside a fixed hero.** Two blocks would describe a day, and the one tapped would be the smaller.
- **Hard minutes always in the open.** Under the cap there is nothing to act on.

## Consequences

- Move and skip take one tap fewer. A finished day's run link takes one more: it is inside "full session".
- The hero has no ring: the bars right under it already show the day against the week.
