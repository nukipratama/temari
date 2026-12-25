---
title: HR zones
description: Max/resting HR input, Karvonen-derived Z1–Z5 with one editable bound per zone, source badges — a row on Settings that opens in place.
tags: [feature, settings]
status: living
reviewed: 2026-12-24
code_refs:
  - resources/js/components/settings/HrZonesPanel.tsx
  - app/Services/Run/Ingest/ActivityPipeline.php
  - app/Services/Run/Plan/ComplianceScorer.php
  - app/Services/Run/Plan/IntentOutcome.php
  - app/Models/RunnerProfile.php
  - resources/js/pages/Settings/Index.tsx
  - app/Http/Controllers/SettingsController.php
  - app/Http/Controllers/RunnerZonesController.php
  - app/Http/Requests/UpdateHrZonesRequest.php
  - app/Models/RunnerProfile.php
  - app/Models/User.php
  - routes/web.php
---

# HR zones

A runner's personal heart-rate zones, so every run is scored against *their* physiology rather than a default. Until they save, the app falls back to a standard profile. This used to be its own page (`/settings/zones`, GET); it's now a row inside [[settings]], on the "your running" card.

**Navigation:** the row lives on `/settings` directly — no route of its own to view it. The three mutation endpoints stay at `/settings/zones`, unchanged: `PATCH` (save), `DELETE` (reset to default), `POST /settings/zones/resync-strava` (pull from Strava). Named routes: `settings.zones.update`, `settings.zones.reset`, `settings.zones.resync`.

## System dependencies

- **Stream analysis** — zones are consumed by [[stream-analysis]] to compute time-in-zone per run.
- **Data model** — `RunnerProfile`, `User::hrProfile()` shapes in [[data-model]].

## The panel

The closed row reads "max 180 · estimated" (or "zones from Strava", "set by you"). Opened, [HrZonesPanel](../../resources/js/components/settings/HrZonesPanel.tsx) says where the zones came from, then draws:

1. **max HR and resting HR** — two bpm inputs, two-up on the mobile column and four-up above 900px. "work them out from max and resting" recomputes the bounds from these, only when tapped.
2. **The five zone bounds** — one input per zone, its **lower** bound. Bounds are derived client-side by `deriveBounds(maxHr, restingHr)` as `round(resting + pct × (max − resting))` using the **Karvonen %HRR** breakpoints `[0.488, 0.664, 0.792, 0.904, 0.968]`, mirrored from the server request so the preview matches the stored result byte for byte.

There is deliberately **no upper-bound field**. `UpdateHrZonesRequest` rejects any submission where a zone's `hi` is not the next zone's `lo`, so every upper bound is already determined by the five lower ones; `saveRequest()` in [settingsDraft](../../resources/js/lib/settingsDraft.ts) widens them back into `{lo, hi}` pairs, with Z5's `hi` fixed at the open-ended sentinel (`999`).

Edits wait in the page's save bar ([[settings]]), which sends `max_hr`, `resting_hr` and the five pairs to `PATCH /settings/zones`. `zoneProblems()` mirrors the server's rules, so a number out of range or zones out of order are marked on the field and shut save.

Source `strava`/`manual` also show "reset to default", and `manual` a scope-gated "resync from Strava". Both ask first in a `TemariNudgeModal`, since each overwrites the zones in place, then act at once and reload just the `hrZones` Inertia prop (`router.reload({ only: ['hrZones'] })`). Unsaved zone edits are dropped then, because the zones they were made on are gone, unless a paused Strava link meant nothing was synced; every other unsaved setting stays.

## Server side

[SettingsController](../../app/Http/Controllers/SettingsController.php)`::resolveHrZones()` builds the `hrZones` prop (`profile` from `User::hrProfile()`, `source`, `stravaSyncedLabel`, `canSyncFromStrava`) alongside Settings' other props — this replaced [RunnerZonesController](../../app/Http/Controllers/RunnerZonesController.php)'s retired `index()`.

`RunnerZonesController` still owns the three mutations, unchanged:

- `update()` validates through [UpdateHrZonesRequest](../../app/Http/Requests/UpdateHrZonesRequest.php), re-keys the submitted zones to `Z1`–`Z5`, and `updateOrCreate`s the [RunnerProfile](../../app/Models/RunnerProfile.php) row under user and profile row locks, so every submitted value is stored even when an import or sync writes at the same time. The model's `saving` hook stamps `hr_zones_changed_at` whenever max/resting/zones change, and a `saved` hook busts the cached Inertia marker once the save commits.
- `resetToDefault()` deletes the profile row, falling back to config defaults.
- `resyncFromStrava()` runs `SyncZonesJob::dispatchSync(..., force: true)` inline (not queued), scope-gated on `profile:read_all`.

Every Strava zone write, from `SyncZonesJob` or `strava:sync-zones`, goes through [RunnerProfile::applyStravaZones](../../app/Models/RunnerProfile.php). It re-reads the user and profile under row locks after the Strava fetch, so a manual save or an account deletion that lands during the fetch wins unless the sync is a forced resync. It requests plan recalibration only when the stored zones actually change. [ZoneFetcher](../../app/Services/Strava/ZoneFetcher.php) stores each Strava range one bpm up, because Strava's `{min, max}` excludes `min` and includes `max` (`{153, 167}` is shown as 154–167), while the app's bands include `lo` and exclude `hi`.

## Estimated zones

Zones without a measured max are estimates, and the card says so ([[zones-without-a-measured-max-are-estimates]]). [HrZonesPanel](../../resources/js/components/settings/HrZonesPanel.tsx) labels the `default` source "estimated from a default max HR" and the `observed` source "estimated from your highest recorded heart rate", followed by one line asking for a max from a race or hard test, or a Strava zone sync.

Heart-rate intent verdicts carry the same caveat. [ComplianceScorer::verdictsFor()](../../app/Services/Run/Plan/ComplianceScorer.php) adds `zones => estimated` to heart-rate-based evidence whenever [RunnerProfile::hasExplicitZones()](../../app/Models/RunnerProfile.php) is false, and [IntentOutcome::detail()](../../app/Services/Run/Plan/IntentOutcome.php) appends "the heart-rate zones behind this are estimated, so it is a rough read". The verdict is unchanged. The app collects no age, so it has no age-predicted max; the default 180 and the observed-peak raise stand.

## The app-wide reconnect nudge

A grant made before `profile:read_all` existed leaves zone sync unavailable, and
[StravaProps](../../app/Services/Inertia/StravaProps.php)'s `stravaZoneScopeMissing` shared prop is
true for exactly those athletes (live connection, no zone scope, never the demo user).
[StravaZoneReconnectBanner](../../resources/js/components/StravaZoneReconnectBanner.tsx) renders it
once in `AppShell`, so it shows on every app page until the scope is granted.

Its copy names the missing scope and the consequence — zone-based reads fall back to estimates —
rather than only asking for a reconnect, and it is **dismissable for the browsing session**: the
close button writes `strava-zone-reconnect-dismissed:<user id>` to `sessionStorage`, so the nudge
stops for this visit and returns on the next one. Session storage rather than a cookie or
`localStorage` on purpose: a permanent dismissal would hide a real capability gap for good, and a
banner that cannot be dismissed at all was the review finding that prompted the change.

## Profile shape & optimal cadence

`User::hrProfile()` in [User.php](../../app/Models/User.php) returns `max_hr`, `resting_hr`, `hr_zones` **and** `optimal_cadence_spm`. When no custom `RunnerProfile` exists, it serves config defaults (including `config('runner.optimal_cadence_spm')`). Note: optimal cadence is part of the stored/served profile but is **not** an editable field in this panel — it is surfaced in run analysis, not tuned here.

## What ingest may and may not change

[ActivityPipeline::reconcileMaxHeartRate()](../../app/Services/Run/Ingest/ActivityPipeline.php) raises `max_hr` when the athlete's own history proves the stored ceiling too low — their peak can never be an underestimate. It reads the highest plausible `max_heartrate` across the **whole** history rather than a maximum accumulated as ingest walks, so the result does not depend on ingest order — `strava:hydrate-backlog` drains oldest-first ([[chronological-hydration-drain]]), and reconciliation would reach the same ceiling walking either direction.

It re-derives the five bands **only** for a profile the athlete never spoke for. [RunnerProfile::hasExplicitZones()](../../app/Models/RunnerProfile.php) marks `strava` and `manual` as statements of intent, and the percentage model must not silently replace them: real Strava zones routinely look nothing like it. Overwriting them left this card captioned "Synced from Strava" over formula-derived numbers, which is how the bug was found.

## See also

[[settings]] · [[data-model]] · [[run-detail]]
