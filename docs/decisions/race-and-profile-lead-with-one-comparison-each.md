---
title: Race and Profile lead with one comparison each
description: Race opens on the target facing the supported time over a line with the gap, Profile on the all-time distance ringed by heart rate zones, and neither repeats a block Plan already shows.
tags: [decision, design, run, profile]
status: accepted
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Race.tsx
  - resources/js/components/race/RaceDuel.tsx
  - resources/js/components/race/RaceResultHero.tsx
  - resources/js/pages/Profile.tsx
  - resources/js/components/profile/ProfileHero.tsx
  - resources/js/components/temari/FaceRing.tsx
---

# Race and Profile lead with one comparison each

Partly supersedes [[the-race-page-sets-the-target-beside-supported-time]]: its sentence no longer names the band (point 3), and times no longer wrap (point 6). What the page compares, and when it says "on track for", stand.

## Context

Race put the target and the supported time in a small card, then the stepping stone and the pacing at full height below it. Profile repeated the race and the season, which Plan shows, and held the records, which are now on Trends. The other pages already open on one block with one figure.

## Decision

The owner picked each page from three rendered options on both grounds.

- **Race opens on two times facing each other**, the target and the supported time at one size, over a line from slower to faster with the gap in words. The sentence says what the gap means; the small line under it names the band and the effort behind it.
- **The stepping stone and the pacing per km are rows** that open on a tap. The pacing stays closed on race day too. The longest-run warning stays open, because it asks for an answer.
- **Race day is lime** and shows the target alone, with the pace it takes.
- **With no race ahead, the last one leads**: the question of how it went, then its result against the target.
- **Profile opens on the all-time distance**, under Temari ringed by where the last twelve weeks of training went. A small zone is only a dot, so a card below lists every share.
- **Profile drops the race, the season and the four records.** One row links to the records.

## Rejected

- **Pacing open on race day.** Offered, and the owner chose one rule for every day.
- **Keeping the season goal on Profile.** It is the one thing the season block held that Plan does not show. It moves to Plan's season card in its own change.

## Consequences

- The season goal and its progress show nowhere until Plan's season card carries them.
- Opening Profile no longer reads the season.
