---
title: Landing page + stranger signup
description: The public surface at / and /login that sells "you vs past you" before it asks for Strava access, and the honest failure paths around it.
tags: [feature, onboarding]
status: living
reviewed: 2026-12-24
code_refs:
  - app/Http/Controllers/RootController.php
  - app/Http/Controllers/Auth/LoginController.php
  - app/Http/Controllers/Auth/StravaAuthController.php
  - app/Support/DataUseStatement.php
  - app/Support/TrainingDisclaimer.php
  - app/Providers/AppServiceProvider.php
  - resources/js/pages/Auth/Login.tsx
  - resources/js/components/landing/PairHero.tsx
  - resources/js/components/landing/MatchFinder.tsx
  - resources/js/components/landing/demoRuns.ts
  - resources/views/errors/429.blade.php
  - scripts/check-entry-chunks.mjs
---

# Landing page

A stranger sees exactly one page, at either of two urls, so it is the landing page and not a sign-in form. `/` is a single route that branches on auth in [RootController](../../app/Http/Controllers/RootController.php) — a guest is served the landing render, a signed-in user is served the dashboard — so the front door needs no redirect hop and no second url. `/login` stays as the addressable door for the sign-in itself (post-logout, an expired session's `url.intended`, a bookmark) and renders the same page. It carries the product premise in full before the Strava button appears: **every run is measured against your own comparable history**, which is [[past-you-engine]] stated in prose. No leaderboards and no cross-user read is a Strava platform requirement as much as a product line, so the copy states it as a promise rather than a feature.

## The verdict first

The page shows the comparison before it explains it: opening → ask → mechanism → the rest of the app → cost → ask.

1. **The opening.** [PairHero](../../resources/js/components/landing/PairHero.tsx) is the app's own `EffortHero`: one run and its match as two rings around temari's face, and the gap as the big number. Three buttons switch the outcome (a better day, a worse one, too early), so a stranger sees that a bad day is named and that a thin history gets no trend.
2. **The first ask.** `ConnectPanel` sits on the first screen at 390 and 1280, also under the error banner.
3. **How the match is found.** [MatchFinder](../../resources/js/components/landing/MatchFinder.tsx) narrows 50 past runs to one, a rule at a time. The rules are readable before the tap, and the match it lands on is the pair the opening shows. They paraphrase [[past-you-engine]] (`PastYouMatcher`, on the run page's `findMatch()` path, which prefers the oldest match): pace band, distance, temperature and climb, and the gap in days; if the matcher's rules change, this section is wrong.
4. **The rest of the app.** [AppCards](../../resources/js/components/landing/AppCards.tsx) draws the app's own parts (`SplitsChart`, the plan's day bars, `StatTile`, the verdict wording from `verdict.ts`).
5. **Your data**, with the training disclaimer, folded behind one row.
6. A closing `ConnectPanel`.

Every number is made up and lives in [demoRuns.ts](../../resources/js/components/landing/demoRuns.ts), so the opening and the match cannot disagree. Parts that link into the app are drawn without their links: a visitor has no run to open.

## Copy comes from the server, never retyped

[LoginController](../../app/Http/Controllers/Auth/LoginController.php) hands down `dataUse` and `trainingDisclaimer` from [DataUseStatement](../../app/Support/DataUseStatement.php) and [TrainingDisclaimer](../../app/Support/TrainingDisclaimer.php) — the same constants `/settings`, `/plan` and the public documents read. A test in [StravaAuthTest](../../tests/Feature/Auth/StravaAuthTest.php) asserts prop equality against those constants, so a retype fails rather than silently drifting. The section renders only when a prop is present, and if the late download fails the same copy is drawn unfolded in its place.

The three legal links stay **plain `<a>` anchors**, not Inertia `<Link>`s: they are what a stranger reads before deciding to connect, so they must resolve even if the SPA runtime never boots. See [[legal-pages]].

## The Strava mark sits on neutral ground

[ConnectPanel](../../resources/js/components/landing/ConnectPanel.tsx) is the one component that renders the Strava brand mark, and it is deliberately a neutral `bg-secondary` block with no effort color or temari on it — Strava's brand guidelines want the mark left alone and given room, and a violation is an API-access revocation risk, not a taste note. The panel renders twice (under the opening and at the end) from one component, so the two can never drift apart.

## Failure paths are honest

- **OAuth denial or a failed token exchange** redirects back with `withErrors()`, surfaced by the `ErrorBanner` that [BareShell](../../resources/js/layouts/BareShell.tsx) mounts. Removing `bareLayout` from this page silently removes that banner.
- **The IP-keyed throttle.** `/auth/strava/redirect` and `/auth/strava/callback` sit behind `throttle:strava-oauth` (10/min per IP, [AppServiceProvider](../../app/Providers/AppServiceProvider.php)) because no session exists to key a limit by until the callback lands — see [[strava-connect]]. Tripping it now renders the branded [429 page](../../resources/views/errors/429.blade.php), which says the attempt was not forwarded to Strava and that the connect has to restart from the beginning. A bare framework 429 left the visitor unable to tell whether retrying was safe, which matters because a tripped callback has already burned its authorization code.

## Budget

This page is the only one an unauthenticated visitor loads, so [check-entry-chunks.mjs](../../scripts/check-entry-chunks.mjs) — which budgets by page source file, not by url, and therefore covers both entry points from one entry — holds its cold first paint under a gzipped budget. The opening and the ask load first; everything between the two asks is one late download, [LandingDetails](../../resources/js/components/landing/LandingDetails.tsx) behind `lazyIsland`. The three-way switch uses plain buttons because `ui/toggle-group` would pull Base UI into the first load.

## See also

[[strava-connect]] · [[onboarding]] · [[legal-pages]] · [[past-you-engine]]
