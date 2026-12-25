---
title: Settings
description: The settings hub at /settings — three cards of rows that state what is saved and open in place, one save bar for every setting, account deletion and logout — a pushed screen reached from the gear on Profile's top bar.
tags: [feature, settings]
status: living
reviewed: 2026-12-24
code_refs:
    - app/Http/Controllers/SettingsController.php
    - app/Http/Controllers/AccountController.php
    - app/Support/RunningBuild.php
    - resources/js/pages/Settings/Index.tsx
    - resources/js/pages/Settings/useSettingsDraft.ts
    - resources/js/lib/settingsDraft.ts
    - resources/js/hooks/useLeaveGuard.ts
    - resources/js/components/settings/SaveBar.tsx
    - resources/js/components/settings/SettingsGroupRow.tsx
    - resources/js/components/settings/NotificationPrefsPanel.tsx
    - resources/js/components/settings/BriefingSendTime.tsx
    - resources/js/components/settings/TestSendButton.tsx
    - resources/js/components/settings/TelegramPanel.tsx
    - resources/js/components/settings/DataUseList.tsx
    - resources/js/components/settings/LegalLinks.tsx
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

**Navigation:** one entry point, two hops. The avatar in [MobileTopBar](../../resources/js/components/MobileTopBar.tsx) links to `/profile` from every bottom-nav screen but Race; that screen's own topbar carries a gear to `/settings`. Settings is a **pushed screen** — a back chevron to Profile, no bottom nav — so it has no in-page nav of its own. `route('settings')` → `/settings` (GET). Named route: `settings`.

Server entry is [SettingsController](../../app/Http/Controllers/SettingsController.php) (`__invoke`), rendering [Settings/Index](../../resources/js/pages/Settings/Index.tsx). It resolves the same Telegram payload the profile page used to (`resolveTelegram()`), including a fresh signed deep-link token per render.

## Rows

Three cards, **your running**, **the app** and **you**, each a list of [SettingsGroupRow](../../resources/js/components/settings/SettingsGroupRow.tsx)s. A closed row states what is saved now ("4x a week · long run Sunday"), and a tap opens its controls in place, so every setting is at most two taps from the top of the page. Once opened, a row stays mounted, so closing it loses nothing.

- **training days** — [TrainingPreferencesCard](../../resources/js/components/settings/TrainingPreferencesCard.tsx), built from the same three controls [[onboarding]] uses (`IconChoiceCard`, `SessionsDial`, `DayPicker`). Fewer runs a week keeps the picked days and asks for some to be taken away. Taking the long run's day away clears the long run and asks for a new one. Moved, skipped and already-run sessions stay when the plan is rebuilt.
- **heart-rate zones** — see [[settings-hr-zones]].
- **your watch** — the intervals.icu connection ([IntervalsIcuPanel](../../resources/js/components/settings/IntervalsIcuPanel.tsx)), see [[intervals-icu]]. The row starts open when the saved key has stopped working.
- **notifications** — two groups, because the user's model is one topic with two questions:
    - _what gets sent_ — one channel-neutral master switch, **Keep me posted** (`notifications_enabled`), covering the post-run story, both recaps, the morning briefing push, word when the supported race time gets quicker, the check on whether a hard run was the all-out time trial, the race-day-tomorrow reminder and the race-outcome check-in, and the streak nudge, and gating Telegram and phone push alike. Under it, **morning briefing** (`briefing_push_enabled`) turns the briefing push off alone, and **send at** (`briefing_push_minute`) fixes its time for every day, on a quarter hour before 22:00 ([[the-briefing-send-time-is-a-quarter-hour]]), or leaves it empty to follow the athlete's runs; both grey out while the master switch is off, though a time that cannot be saved stays open to correct ([[the-briefing-arrives-an-hour-before-you-run]]). Full behaviour in [[telegram-notifications]].
    - _where it goes_ — Telegram and web push ([PushNotificationToggle](../../resources/js/components/PushNotificationToggle.tsx), rendered once a VAPID key is configured; only iOS and iPadOS need a Home-Screen install first, every other browser that supports push offers "turn on" straight away), each with a **mute** toggle once connected (the push mute covers all your devices, not only the one in hand): off keeps the link and simply stops delivery, so re-enabling needs no re-auth. An athlete wired to both gets every notification on each, by design; the group's note says so and that muting one keeps just the other, so there is no separate preferred-channel setting. The in-app inbox is not listed here: it is never muted, because muting it would lose history rather than spare an interruption ([[inbox-is-an-always-on-channel]]). The destructive "Disconnect" / "Turn off" sits demoted beneath the row it belongs to, and Disconnect asks first. Plus the "Send test notification" button, which lives here rather than with the types because what it proves is that a channel can reach you — it has a 60s cooldown and a pending state, for the reasons in [[telegram-notifications]].
- **light or dark** — the light / dark / system toggle group ([AppearanceCard](../../resources/js/components/settings/AppearanceCard.tsx)), full-width at every viewport. The page changes ground on save, not on the tap.
- **put temari on your home screen** — an install button, rendered only while the browser offers its install prompt, so it never shows on iOS or inside the installed app ([InstallAppSection](../../resources/js/components/settings/InstallAppSection.tsx)); see [[installed-app-shell]].
- **your data** — the plain-language data-use statement, server-supplied from [DataUseStatement](../../app/Support/DataUseStatement.php) so the page and the public terms/privacy pages cannot word it differently. It gains an intervals.icu point while that connection exists. The page shows a one-line summary of each Strava, AI and deletion point with a `learn more` toggle that opens the server text verbatim ([DataUseList](../../resources/js/components/settings/DataUseList.tsx)); the intervals.icu point shows as written. Why it says what it says: [[strava-data-compliance]]. Below it, links to the three public documents in [[legal-pages]].
- **account** — a **button pair**: a bordered full-width "log out" that becomes an auto-width row item above 900px, and a bare destructive "delete account" beneath it. Logging out goes through [signOut](../../resources/js/components/settings/AccountActions.tsx), which unsubscribes this device from web push first and posts `/logout` with the device's `push_endpoint`, so [StravaAuthController::logout](../../app/Http/Controllers/Auth/StravaAuthController.php) deletes that one subscription even when the browser unsubscribe fails; signing out stops pushes on that device only, and the athlete's other devices stay subscribed. Delete account is covered below.

Inside the notifications and watch rows every line is one primitive. [SettingsRow](../../resources/js/components/ui/SettingsRow.tsx) takes an optional `control` slot that replaces its chevron, so toggle rows and navigation rows share a layout instead of each inventing padding and type; a row carrying a control is never itself tappable, since a row that both navigates and holds a switch gives two different outcomes for taps a few pixels apart. The switch itself is [Switch](../../resources/js/components/ui/Switch.tsx), promoted out of this page once more than one place needed it. Renamed from `Toggle.tsx` when shadcn's own `toggle.tsx` (an unrelated pressed-button control, since deleted) would have collided with it by case.

The page opens with its [PageTitle](../../resources/js/components/ui/PageTitle.tsx) and carries **no back affordance in its body**: Settings is a pushed screen, and the top bar's back chevron (to Profile) is the way out. See [[installed-app-shell]] for how the top bar decides what gets a back button.

Under the last card, one centred line names the running build (`v0.8.0 · eaca792`): the latest release in the commit's history, then the short commit ([RunningBuild](../../app/Support/RunningBuild.php)). [ci-image.yml](../../.github/workflows/ci-image.yml) bakes both into the image, so the line is absent anywhere else. A release is published after its build is live, so its number shows from the next deploy.

## Saving

Every setting saves the same way ([[settings-save-through-one-bar]]): a change waits in [SaveBar](../../resources/js/components/settings/SaveBar.tsx) until the runner taps save. Actions (connect, disconnect, reset or resync zones, test notification, log out, delete account) are not settings, so they keep their own buttons and run at once.

- **The draft.** [useSettingsDraft](../../resources/js/pages/Settings/useSettingsDraft.ts) holds the unsaved values above the rows, and [settingsDraft](../../resources/js/lib/settingsDraft.ts) counts what differs from the saved ones. Runs a week, days and the long run count as one change, as do the five zone bounds. A setting put back by hand stops counting.
- **The bar** shows how many changes there are and whether they rebuild the plan, with undo and save. A count of days that does not match the week, picked days with no long run, a number out of range or a briefing time in the quiet hours shuts save and shows the reason.
- **Saving** writes the theme to the device, then sends each changed group to its own endpoint one after another (notifications, zones, training), stopping at the first refusal. What did not save stays as a change, and the button becomes "try again".
- **Leaving** with unsaved changes asks first ([useLeaveGuard](../../resources/js/hooks/useLeaveGuard.ts)): links, the back chevron, browser or phone Back, and logging out get temari's own question, and "leave" after Back goes to Profile when no page is behind this one; closing or reloading the page gets the browser's, which iOS Safari may not show.

The bar sits above the phone keyboard ([useKeyboardInset](../../resources/js/hooks/useKeyboardInset.ts)). While it is up the page gains room at its end, and `--dock` in [app.css](../../resources/css/app.css) lifts toasts above it.

## Account deletion

"Delete account" is the owner-facing way to release a Strava-account binding (one Strava account = one user, reused on every re-login). A confirmation modal guards against accidental deletion; confirming issues `router.delete('/account')` → [AccountController](../../app/Http/Controllers/AccountController.php) `destroy()`, which removes today's intervals.icu workout (best effort) and releases the mirrored Strava grant through [UserEraser](../../app/Services/User/UserEraser.php) before deleting the user, then logs them out, invalidates the session, and redirects to `/login` with a friendly flash.

The grant ledger keeps the encrypted refresh token if Strava cannot release it, so `strava:slots` and the daily orphan retry can try again after the account is gone. The `User` model's `deleting` hook still marks the local connection revoked and writes a sync log; that local state change alone does not release the OAuth grant. The shared **demo** account can't be deleted (`AccountController` rejects `is_demo` with an error flash; the delete-account button is not rendered for the demo account).

## See also

[[profile]] · [[settings-hr-zones]] · [[telegram-notifications]] · [[strava-connect]] · [[intervals-icu]]
