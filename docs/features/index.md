---
title: Features — Map of Content
description: Hub for user-facing feature walkthroughs
tags: [feature, moc]
status: living
reviewed: 2026-10-09
---

# Features

One walkthrough per user-facing area — what it does and where it lives in the code. Start from [[DESIGN]] for how these fit together.

## Notes

_Pages_
- [[landing]] — /login as the public landing page: the Past You comparison, how a match is found, the sourced legal copy, and the honest throttle path
- [[dashboard]] — the home screen: today's session, the week plan, then the Past You verdict and its evidence
- [[run-history]] — Feed/Calendar, weekly snapshots, week deep link
- [[run-detail]] — single run: story + adaptive claims lenses, route map, splits, HR zones
- [[run-qa]] — ask about this run: run-derived suggested questions, an answer scoped to that one activity
- [[profile]] — lifetime distance, zones, paces, profile voice
- [[settings]] — Settings hub (Telegram toggles, HR-zone entry, account deletion)
- [[settings-hr-zones]] — HR zones (Karvonen zones)
- [[intervals-icu]] — intervals.icu connection (Settings → Integrations)
- [[legal-pages]] — the three public documents (terms, privacy, training disclaimer)
- [[narration-devtools]] — narration spend + per-athlete overview (ops-gated)
- [[narration-athlete-page]] — one athlete's narration: spend, per-block cost and tool trace, the operator actions, and flag-to-replay (ops-gated)
- [[race-projection]] — Race, the goal race and fitted-Riegel finish-time projection (the fitness trend chart moved to Trends)
- [[plan-periodizer]] — Plan, the deterministic periodizer, readiness clamp, and volume redistribution
- [[trends]] — Trends, the supported time over the race's season with Temari's read, then this week, the load, the records and the race in one line

_Collection_
- [[cards-collection]] — the Card's reveal + full view (rarities, badges, special moves); browsing/filtering by rarity is inline on [[run-history]]
- [[share-card]] — the run's share image: one browser renderer, four card styles and six stickers, coloured by the run's effort like the run page
- [[records]] — `/records`, opened from Trends: every PR and how it came down

_Systems_
- [[recaps]] — weekly/monthly/persona narratives across the app
- [[gamification]] — milestones, rarities, special moves engine
- [[vibe-and-mood]] — the daily vibe matrix + run mood that drive Temari's tone
- [[strava-connect]] — OAuth, sync, webhook
- [[onboarding]] — first-connect wizard and the DB-backed gate
- [[telegram-notifications]] — link a Telegram account, the master switch and channel mutes, post-run + weekly-recap push
- [[notification-inbox]] — /inbox, the durable record of what Temari sent, with celebration replay
- [[admin-cost-and-rate-limit-alerts]] — the maintainer-facing Telegram alerts for LLM spend and the shared Strava read budget
- [[streak-reminders]] — Saturday nudges for at-risk weekly streaks, on any wired channel
- [[temari-mascot]] — the living brand mark (the logo's arcs posed per mood), its presentation modes, and the fixed brand mark
- [[feedback]] — "this is wrong" on a plan day or a narration, written to a table the owner reads in tinker
- [[installed-app-shell]] — Home-Screen install: edge-to-edge status bar, launch image, top bar with back button, touch feel, edge-swipe back
