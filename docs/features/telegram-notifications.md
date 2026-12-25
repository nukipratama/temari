---
title: Telegram notifications
description: Linking a Telegram account, the per-type notification toggles, and how post-run / weekly-recap / monthly-recap narration is pushed to the bot.
tags: [feature, telegram]
status: living
reviewed: 2026-10-09
code_refs:
  - app/Services/Telegram/TelegramClient.php
  - app/Services/Telegram/TelegramLinkToken.php
  - app/Services/Telegram/NotifiableAnalysisTypes.php
  - app/Services/Telegram/NotificationEligibility.php
  - app/Services/Telegram/AnalysisMessagePresenter.php
  - app/Jobs/Telegram/HandleTelegramUpdateJob.php
  - app/Notifications/AnalysisReadyNotification.php
  - app/Notifications/Channels/TelegramChannel.php
  - app/Notifications/StreakReminderNotification.php
  - app/Notifications/TestNotification.php
  - app/Console/Commands/AI/DailyBriefingCommand.php
  - app/Console/Commands/Gamification/StreakRemindCommand.php
  - app/Http/Controllers/Telegram/TelegramWebhookController.php
  - app/Http/Controllers/Telegram/TelegramConnectionController.php
  - app/Services/Inertia/NotificationProps.php
  - app/Console/Commands/Telegram/SetWebhookCommand.php
  - app/Console/Commands/Telegram/ListenCommand.php
  - app/Http/Controllers/SettingsController.php
  - resources/js/pages/Settings/Index.tsx
  - routes/web.php
---

# Telegram notifications

The first outbound channel: Temari pushes the most "alive" narration to the user's Telegram so the companion feels present without them opening the app. Three events notify, all keyed off the same chokepoint that finalizes any narration ([[ai-pipeline]]): the **post-run speech** (minutes after a Strava activity syncs), the **weekly recap** (04:00 Monday, once quiet hours end), and the **monthly recap** (start of the next month). Nothing goes out from 22:00 to 04:00 WIB: a notification triggered then is held and released at 04:00 ([[quiet-hours-hold-every-notification]]). Each is an independent opt-in toggle; adding another event is one entry in [NotifiableAnalysisTypes](../../app/Services/Telegram/NotifiableAnalysisTypes.php). A fourth push, the **streak reminder** (Saturday 18:00, see [[streak-reminders]]), goes out over the same channels but isn't narration-keyed and has no toggle of its own: it piggybacks `weekly_recap`.

No narration has a manual push button. The run detail page's was cut first, and the weekly (Feed) and monthly (Calendar) recap buttons followed, since the athlete is already reading the recap on the page that offered to send it. Every narration push is automatic, and the in-app inbox ([[inbox-is-an-always-on-channel]]) always keeps a copy. "Send test notification" has a 60-second [Cooldown](../../app/Support/Cooldown.php), since it is a setup-time tool pressed while someone is iterating on a channel that is not working yet. The daily briefing fires once per day per user (the `Analysis` row is upserted per date-keyed discriminator, so `markDone()` fires at most once for that day's row).

## Setup (one-time, out of band)

A bot is created in Telegram's @BotFather (`/newbot`), which also sets its name, @username, and avatar — the bot's distinct identity. The token lands in `.env` (`TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET`), wired through [config/services.php](../../config/services.php). A token's webhook and `getUpdates` polling are mutually exclusive, so use **two bots**: a prod bot (webhook) and a separate test bot (polled locally). [TelegramClient](../../app/Services/Telegram/TelegramClient.php) wraps the Bot API over the `Http` facade.

- **Prod** registers the push webhook once via `telegram:set-webhook` ([SetWebhookCommand](../../app/Console/Commands/Telegram/SetWebhookCommand.php)). The `TELEGRAM_WEBHOOK_SECRET` may only contain `A-Z a-z 0-9 _ -` (1-256 chars) per Telegram's API; a base64 value (the `+ / =` from `key:generate`) is rejected with an opaque 400, so the command validates the charset up front and suggests `openssl rand -hex 32`.
- **Local dev** runs `telegram:listen` ([ListenCommand](../../app/Console/Commands/Telegram/ListenCommand.php)), a manual foreground long-poll (like `queue:listen`, never scheduled) that needs no public URL and feeds the same linking job the webhook does.

## Linking an account

Telegram has no OAuth, so the logged-in web session carries its identity through the bot. The Settings page ([SettingsController](../../app/Http/Controllers/SettingsController.php) `resolveTelegram()`) mints a signed deep-link token ([TelegramLinkToken](../../app/Services/Telegram/TelegramLinkToken.php), 60-min TTL) and renders a Telegram row ("Connect it so Temari can keep you posted") linking out to `t.me/<bot>?start=<token>`. The shared demo account gets no token at all (`connect_url` is null on Settings and onboarding), so its row opens the demo-blocked modal and the page data carries nothing to copy into Telegram.

When the user taps Start, the update reaches [HandleTelegramUpdateJob](../../app/Jobs/Telegram/HandleTelegramUpdateJob.php) — via the webhook ([TelegramWebhookController](../../app/Http/Controllers/Telegram/TelegramWebhookController.php), CSRF-exempt and gated on the `X-Telegram-Bot-Api-Secret-Token` header) in prod, or `telegram:listen` in dev. Both intake paths claim the Telegram `update_id` in [TelegramUpdateReceipt](../../app/Models/TelegramUpdateReceipt.php) before dispatch, so webhook retries and listener restarts do not process the same update twice. If dispatch or synchronous handling throws, the receipt is released and the error is rethrown so the update can be retried. A `/start` from any chat but a private one (a group, supergroup or channel) is answered with a reply to link from a direct chat, and the token stays unused. Otherwise it verifies the token (signature + expiry), then claims the token hash and links the server-reported `chat_id` in one database transaction. Only the winning claim queues [SendTelegramLinkWelcomeJob](../../app/Jobs/Telegram/SendTelegramLinkWelcomeJob.php), whose retries do not repeat the link. A replayed token is answered as expired without changing the connection. A token that resolves to the demo account gets the generic reply and links nothing. A chat with an active link on another account is refused with a reply to disconnect it there first, and the token stays unused for a retry; the same reply answers a link that loses the `chat_id` unique key to a concurrent one. `/stop` revokes. All reply copy is Temari-voiced in [TelegramReplies](../../app/Services/Telegram/TelegramReplies.php). Durable receipts are pruned after seven days and token-use claims after expiry; the decisions are recorded in [[durable-telegram-update-receipts-and-link-claims]].

## Preferences + disconnect

The Settings page ([Settings/Index.tsx](../../resources/js/pages/Settings/Index.tsx)) groups these in one **notifications** row: a *what gets sent* group with the **Keep me posted** master switch (`notifications_enabled`, the channel-neutral [NotificationPreference](../../app/Models/NotificationPreference.php) column) and, under it, the morning briefing's own switch and send time ([[the-briefing-arrives-an-hour-before-you-run]]), and a *where it goes* group where each outbound channel carries its own **mute** toggle (`telegram_enabled`, `push_enabled`; the in-app inbox has no toggle because it is never muted) with the destructive "Disconnect" / "Turn off" action demoted beneath it (see [[settings]]); Telegram's Disconnect asks first in a `TemariNudgeModal`; [TelegramConnectionController](../../app/Http/Controllers/Telegram/TelegramConnectionController.php) persists the toggles when the page's save bar is tapped, and revokes on disconnect. The Telegram connect button keeps Telegram's brand mark and blue (not recolored), the way the Strava button is left as-shipped (see [[strava-connect]]). There is no dedicated streak-reminder toggle: the [[streak-reminders]] Saturday nudge is covered by the same master switch ([StreakReminderNotification](../../app/Notifications/StreakReminderNotification.php), [StreakRemindCommand](../../app/Console/Commands/Gamification/StreakRemindCommand.php)), which names it in its description rather than leaving it hidden behind a recap toggle.

## Sending

`AnalysisRowState::markDone()` fans out [AnalysisReadyNotification](../../app/Notifications/AnalysisReadyNotification.php), a queued Laravel notification. Its `via()` resolves the user behind the analysis ([NotificationEligibility](../../app/Services/Telegram/NotificationEligibility.php)) and gates the send: a configured bot token, a non-revoked connection, the recency window, and the master-switch opt-in (the demo identity is routed to the inbox alone, see [[demo-notifications-are-inbox-only]]). Queued deliveries recheck current notification preferences before each channel sends. An unwired or opted-out user resolves to no channels and nothing is enqueued. Delivery runs in [TelegramChannel](../../app/Notifications/Channels/TelegramChannel.php) and [IdempotentWebPushChannel](../../app/Notifications/Channels/IdempotentWebPushChannel.php); both use the unique `(analysis_id, channel)` row and stamp a claim version before sending. A worker can settle only its own version, so a late finish cannot overwrite a retry. Failed rows can be claimed again. A sweep every five minutes leaves a web-push claim pending for more than 15 minutes unchanged and queues a web-push retry job, which takes that stale claim over with a new version ([[queue-resilient-stale-web-push-retries]]); if the analysis or its user is gone, or current preferences no longer allow web push, the retry settles the stale claim as `Failed` with the reason. Stale Telegram claims become terminal `Abandoned` because Telegram may already have accepted the message. A keyed Telegram send that loses its connection to the Bot API (a read timeout, say) settles as `Abandoned` the same way, with no retry; a keyless one (streak, test) still rethrows so its queued retry can resend. The `Notification Delivery` Pulse card shows abandoned rows for operator review; there is no manual resend, and the in-app inbox still holds the narration. This accepts possible duplicate web pushes to avoid losing a push after a worker crash while avoiding automatic duplicate Telegram messages; the crash-window decision is in [[fenced-notification-delivery-recovery]]. The completion-hook side and its guards live in [[ai-pipeline]]. A link is revoked only on a chat-specific failure: 403 "bot was blocked by the user" or "user is deactivated", and 400 "chat not found". A 401 or 404 means the bot token or config is wrong for everyone, so the link stays, one hourly maintainer alert fires ([MaintainerAlerter::telegramBotRejected()](../../app/Services/Ops/MaintainerAlerter.php)), and the job fails so a retry can resend after the fix. Any other 4xx (a parse error, empty or oversized text) marks the delivery failed, logs `telegram.send.rejected`, and keeps the link without retrying. Laravel notification channels let web push join as a single `via()` entry. The claim and recovery implementation is at [`NotificationDeliveryClaim::claim()`](../../app/Services/Notifications/NotificationDeliveryClaim.php) and [`recoverStale()`](../../app/Services/Notifications/NotificationDeliveryClaim.php); the scheduled sweep is the `notifications:recover-deliveries` entry in [routes/console.php](../../routes/console.php).

A push service rejects a web push in its per-subscription report rather than by throwing, so the web-push channel reads those reports. One accepting subscription records `sent`. When none accepted and any failure was a 429, 5xx or network error, the row records `failed` and the queued notification retries, after the push service's `Retry-After` (capped at ten minutes) when it sent one ([ReleaseTransientWebPush](../../app/Listeners/ReleaseTransientWebPush.php)) and on the notification's backoff otherwise. Any other rejection (400, 403, 413, or a 404/410 that also deletes the expired subscription) records `failed` with its status codes and is not retried.

The message shares one **title → body** shape across Telegram and web push, both built from [AnalysisMessagePresenter](../../app/Services/Telegram/AnalysisMessagePresenter.php) (`title()` + `format()`). The **title** is a dynamic, data-aware line — an emoji plus a short first-person phrase: `Your 8.2K run is in` (the run distance, dropped when unknown), `Your weekly recap is ready`, and `Your July recap is ready` (the month named from the recap's discriminator, falling back to `Your monthly recap is ready` when blank). Below the title sits a blank line, the LLM narration verbatim, a one-line metrics summary (distance · duration · pace · HR, each dropped when null) for post-run, and a tap-through deep link to the activity, run-history, or calendar page. Web push carries the same title, and its body is the narration cut to fit a lock screen by [PushBody](../../app/Notifications/Messages/PushBody.php): whole sentences up to about 180 characters, or, when the first sentence alone runs longer, the words that fit plus `…`. The body then shortens further if the JSON-encoded payload would pass the push service's 4078-byte limit (emoji encode as `\uXXXX` escapes). The morning briefing push uses the same cut. Tapping the push opens the full narration; Telegram and the inbox keep it whole. Web push is sent at `Urgency: high` so the OS doesn't defer it under Low Power Mode.

Each outbound channel rechecks current routing through [ChannelRouter](../../app/Services/Notifications/ChannelRouter.php) when queued work runs, before taking a delivery claim. A mute or disconnect set after enqueue therefore suppresses that channel without creating or consuming a claim; the already-selected in-app inbox delivery is unaffected. Direct maintainer alerts remain outside this product-delivery recheck.

## See also

[[ai-pipeline]] · [[telegram-account-linking]] · [[strava-connect]] · [[profile]]

## Two independent axes: what, and where

Preferences answer two separate questions, and crossing them would give a matrix nobody wants to configure.

- **What** — `notifications_enabled`, one channel-neutral master switch over everything Temari initiates (post-run story, weekly and monthly recap, streak nudge): it gates Telegram and push alike. It replaced three per-type toggles, which asked the user to curate a list nobody wanted to curate and still left the streak nudge unnamed. One notification sits outside it on purpose: [StravaDisconnectedNotification](../../app/Notifications/StravaDisconnectedNotification.php) is the app reporting that a wired integration stopped working rather than something Temari initiated, so the switch's own list is what it keeps meaning (see [[notification-inbox]]); the channel mutes still bind it.
- **Where** — `telegram_enabled` / `push_enabled`, a **non-destructive mute**, over the two *outbound* channels only. The in-app inbox is a third channel with neither a wiring step nor a mute, so it always receives; muting a record loses history rather than sparing an interruption ([[inbox-is-an-always-on-channel]]). Off means the channel stays wired and simply receives nothing. That is the entire point: the only previous way to stop a channel was to revoke the Telegram link or drop the push subscription, both expensive to undo — push needs a fresh browser permission grant, unrecoverable on iOS once denied.

A missing preference row still means all-on for both axes.

### What the mute does not cover

Two Telegram paths deliberately bypass `ChannelRouter`, and the Settings copy says so rather than letting the toggle overclaim:

- **Maintainer alerts** ([MaintainerAlerter](../../app/Services/Ops/MaintainerAlerter.php)) — dead-lettered AI blocks, generation pause/resume transitions, the cost and rate-limit alerts ([[admin-cost-and-rate-limit-alerts]]), sent straight to every `is_admin` user's chat. These are operational, not product, and the service is Telegram-only: honouring the mute would not reroute them, it would delete them, and the failure they exist to catch is the one you otherwise notice days late. Pinned by a test.
- **Bot replies** ([HandleTelegramUpdateJob](../../app/Jobs/Telegram/HandleTelegramUpdateJob.php)) — the responses to `/start` and `/stop`. Replying to a message the user just sent is not a notification, and muting it would make the bot look broken.

Everything else routes through `ChannelRouter`.

### One router, six former call sites

"Where can this user be reached" used to be answered in six places with three different answers — only `AnalysisReadyNotification` checked that a Telegram bot token was configured, so the other five would route to a channel that could not possibly send. [ChannelRouter](../../app/Services/Notifications/ChannelRouter.php) now owns it, and unifying them applied that check everywhere.

It exposes both a per-user resolution and a **query scope**, because [StreakRemindCommand](../../app/Console/Commands/Gamification/StreakRemindCommand.php) and [MorningBriefingPushCommand](../../app/Console/Commands/Notifications/MorningBriefingPushCommand.php) select users in bulk. Both answer the *outbound* question — `canReach()` is deliberately not `channelsFor() !== []`, which the always-on inbox would make trivially true — so a mute-aware scope still keeps the Saturday nudge to users it can reach in time. A test asserts the scope and the per-user check never disagree.
