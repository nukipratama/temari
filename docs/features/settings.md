---
title: Settings
description: The settings hub at /settings — appearance, notification types and channels, integrations, training preferences, the HR-zone entry, account deletion, and logout — a pushed screen reached from the gear on Profile's top bar.
tags: [feature, settings]
status: living
reviewed: 2026-10-16
code_refs:
    - app/Http/Controllers/SettingsController.php
    - app/Http/Controllers/AccountController.php
    - resources/js/pages/Settings/Index.tsx
    - resources/js/components/settings/NotificationPrefsPanel.tsx
    - resources/js/components/settings/BriefingSendTime.tsx
    - resources/js/components/settings/TestSendButton.tsx
    - resources/js/components/settings/TelegramPanel.tsx
    - resources/js/components/settings/DataUseList.tsx
    - resources/js/components/settings/LegalLinks.tsx
    - resources/js/components/settings/SourceCodeLink.tsx
    - resources/js/components/settings/AccountActions.tsx
    - resources/js/components/settings/TrainingPreferencesCard.tsx
    - resources/js/components/settings/AppearanceCard.tsx
    - resources/js/components/settings/InstallAppSection.tsx
    - resources/js/components/settings/IntervalsIcuPanel.tsx
    - resources/js/components/UserAvatarLink.tsx
    - routes/web.php
---

# Settings

`/settings` is the one home for user settings. They were once scattered on Profile (`/profile`), then reached via a single row at the bottom of that page. The legacy `/pengaturan` redirect was deleted along with every other legacy redirect ([routes/web.php](../../routes/web.php)).

**Navigation:** one entry point, two hops. The avatar in [MobileTopBar](../../resources/js/components/MobileTopBar.tsx) links to `/profile` from every bottom-nav screen; that screen's own topbar carries a gear to `/settings`. Settings is a **pushed screen** — a back chevron to Profile, no bottom nav — so it has no in-page nav of its own. `route('settings')` → `/settings` (GET). Named route: `settings`.

Server entry is [SettingsController](../../app/Http/Controllers/SettingsController.php) (`__invoke`), rendering [Settings/Index](../../resources/js/pages/Settings/Index.tsx). It resolves the same Telegram payload the profile page used to (`resolveTelegram()`), including a fresh signed deep-link token per render.

## Sections

- **Notifications** — one section holding two groups, because the user's model is one topic with two questions rather than three unrelated ones:
    - _What gets sent_ — one channel-neutral master switch, **Keep me posted** (`notifications_enabled`), covering the post-run story, both recaps, the morning briefing push, word when the supported race time gets quicker, the check on whether a hard run was the all-out time trial, the race-day-tomorrow reminder and the race-outcome check-in, and the streak nudge, and gating Telegram and phone push alike. Under it, **morning briefing** (`briefing_push_enabled`) turns the briefing push off alone, and **send at** (`briefing_push_minute`) fixes its time for every day, on a quarter hour before 22:00 ([[the-briefing-send-time-is-a-quarter-hour]]), or leaves it empty to follow the athlete's runs; both grey out while the master switch is off ([[the-briefing-arrives-an-hour-before-you-run]]). Full behaviour in [[telegram-notifications]].
    - _Where it goes_ — Telegram and web push ([PushNotificationToggle](../../resources/js/components/PushNotificationToggle.tsx), rendered once a VAPID key is configured; only iOS and iPadOS need a Home-Screen install first, every other browser that supports push offers "turn on" straight away), each with a **mute** toggle once connected (the push mute covers all your devices, not only the one in hand): off keeps the link and simply stops delivery, so re-enabling needs no re-auth. An athlete wired to both gets every notification on each, by design; the group's note says so and that muting one keeps just the other, so there is no separate preferred-channel setting. The in-app inbox is not listed here: it is never muted, because muting it would lose history rather than spare an interruption ([[inbox-is-an-always-on-channel]]). The destructive "Disconnect" / "Turn off" sits demoted beneath the row it belongs to, and Disconnect asks first. Plus the "Send test notification" button, which lives here rather than with the types because what it proves is that a channel can reach you — it has a 60s cooldown and a pending state, for the reasons in [[telegram-notifications]].
- **Appearance** — the Light / Dark / System toggle group ([AppearanceCard](../../resources/js/components/settings/AppearanceCard.tsx)). Unlike the HR-zone grid below it, this control takes **no** wide step: it is full-width at every viewport, as the prototype has it.
- **App** — an Install button, rendered only while the browser offers its install prompt, so it never shows on iOS or inside the installed app ([InstallAppSection](../../resources/js/components/settings/InstallAppSection.tsx)); see [[installed-app-shell]].
- **Integrations** — one row per connected service, after Notifications. Today that is intervals.icu only ([IntervalsIcuPanel](../../resources/js/components/settings/IntervalsIcuPanel.tsx)), an inline disclosure holding the connect form; see [[intervals-icu]]. A row, not a card per service, as the lists rule in the design system asks.
- **Running** — [TrainingPreferencesCard](../../resources/js/components/settings/TrainingPreferencesCard.tsx) first, then the HR-zone disclosure. Preferences are an always-open card, not a disclosure, built from the same three controls [[onboarding]] uses (`IconChoiceCard`, `SessionsDial`, `DayPicker`) rather than a parallel set of pill buttons. Saving them rebuilds the plan, so save asks first and says that moved, skipped and already-run sessions stay. Zones stay an inline expand/collapse, not a separate page; see [[settings-hr-zones]].
- **Your data** — the plain-language data-use statement, server-supplied from [DataUseStatement](../../app/Support/DataUseStatement.php) so the page and the public terms/privacy pages cannot word it differently. It gains an intervals.icu point while that connection exists. Why it says what it says: [[strava-data-compliance]].
- **The fine print** — a tight label-and-chevron list linking out to the three public documents in [[legal-pages]]. No icons and no per-row descriptions: the three titles are self-describing, and the prototype draws the list this way.
- **Open source** — one [SettingsRow](../../resources/js/components/ui/SettingsRow.tsx) linking to the public repository in a new tab, the AGPL-3.0 section 13 source offer for people using the running app.
- **Account** — not a row list but a **button pair**: a bordered full-width "Log out" that becomes an auto-width row item above 900px, and a bare destructive "Delete account" beneath it. Logging out goes through [signOut](../../resources/js/components/settings/AccountActions.tsx), which unsubscribes this device from web push first and posts `/logout` with the device's `push_endpoint`, so [StravaAuthController::logout](../../app/Http/Controllers/Auth/StravaAuthController.php) deletes that one subscription even when the browser unsubscribe fails; signing out stops pushes on that device only, and the athlete's other devices stay subscribed. Delete account is covered below.

Inside the notifications card every line is one primitive. [SettingsRow](../../resources/js/components/ui/SettingsRow.tsx) takes an optional `control` slot that replaces its chevron, so toggle rows and navigation rows share a layout instead of each inventing padding and type; a row carrying a control is never itself tappable, since a row that both navigates and holds a switch gives two different outcomes for taps a few pixels apart. The switch itself is [Switch](../../resources/js/components/ui/Switch.tsx), promoted out of this page once more than one place needed it. Renamed from `Toggle.tsx` when shadcn's own `toggle.tsx` (an unrelated pressed-button control, since deleted) would have collided with it by case.

The page opens with [PageHero](../../resources/js/components/ui/PageHero.tsx) like every other screen. It previously used a bare `<h1>`, which made it the one page that looked like it belonged to a different product.

It carries **no back affordance in the page body**: Settings is a pushed screen, and the top bar's back chevron (to Profile) is the one way out, so a breadcrumb would be a redundant second. HR zones is an inline disclosure on this same page, not a pushed screen of its own — see [[installed-app-shell]] for how the top bar decides what gets a back button.

## Account deletion

"Delete account" is the owner-facing way to release a Strava-account binding (one Strava account = one user, reused on every re-login). A confirmation modal guards against accidental deletion; confirming issues `router.delete('/account')` → [AccountController](../../app/Http/Controllers/AccountController.php) `destroy()`, which removes today's intervals.icu workout (best effort) and releases the mirrored Strava grant through [UserEraser](../../app/Services/User/UserEraser.php) before deleting the user, then logs them out, invalidates the session, and redirects to `/login` with a friendly flash.

The grant ledger keeps the encrypted refresh token if Strava cannot release it, so `strava:slots` and the daily orphan retry can try again after the account is gone. The `User` model's `deleting` hook still marks the local connection revoked and writes a sync log; that local state change alone does not release the OAuth grant. The shared **demo** account can't be deleted (`AccountController` rejects `is_demo` with an error flash; the delete-account button is not rendered for the demo account).

## See also

[[profile]] · [[settings-hr-zones]] · [[telegram-notifications]] · [[strava-connect]] · [[intervals-icu]]
