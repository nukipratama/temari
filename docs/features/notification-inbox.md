---
title: Notification inbox
description: The /inbox notification centre — a growing window over everything Temari sent, each row a deep link back into the page it was about.
tags: [feature, notifications]
status: living
reviewed: 2026-12-17
code_refs:
  - app/Http/Controllers/InboxController.php
  - app/Models/InboxNotification.php
  - app/Listeners/HoldNotificationsInQuietHours.php
  - app/Http/Controllers/Api/NotificationReadController.php
  - app/Services/Inertia/NotificationProps.php
  - resources/js/pages/Inbox.tsx
  - resources/js/components/inbox/InboxRow.tsx
  - resources/js/components/inbox/inboxBuckets.ts
  - resources/js/components/NotificationBell.tsx
  - resources/js/lib/appBadge.ts
  - app/Http/Middleware/MarkPushedInboxRowRead.php
---

# Notification inbox

`/inbox` is the read side of the always-on in-app channel ([[inbox-is-an-always-on-channel]]).
Every row is something Temari already sent; nothing is written here, and nothing is deleted here.

## The kinds

Fourteen, each with its own row treatment ([NotificationKind](../../app/Enums/NotificationKind.php)).
Where a row goes is the router's call ([[inbox-is-an-always-on-channel]]), never the kind's.

| kind | what fires it | channels | opens |
|---|---|---|---|
| `post_run` | `post_run_speech` finishing after an ingest | inbox · Telegram · push | the run |
| `weekly_recap` | Monday's recap | inbox · Telegram · push | that week in history |
| `monthly_recap` | the 1st's recap | inbox · Telegram · push | that month on the calendar |
| `streak_reminder` | Saturday 18:00, one per at-risk week | inbox · Telegram · push | the dashboard |
| `plan_clamp` | a rest day being stepped down | inbox only | the dashboard |
| `strava_disconnected` | the Strava grant being revoked | inbox · Telegram · push | the profile, where the reconnect button is |
| `intervals_icu_disconnected` | intervals.icu rejecting the athlete's key during a sync | inbox · Telegram · push | Settings, where the reconnect form is |
| `race_tomorrow` | 18:00 the evening before an active race goal's date | inbox · Telegram · push | the race page |
| `race_outcome` | 09:00 the morning after a race whose outcome is still pending | inbox · Telegram · push | the race page, where the athlete confirms a run, enters a time or says they did not run |
| `fitness_improved` | 10:00 daily, when the supported VDOT has risen at least 0.5 above the last noted one, at most once a week ([[supported-race-time-from-recent-efforts]]) | inbox · Telegram · push | the race page |
| `time_trial` | 09:05 daily, once per finished time trial whose run on the day missed the trial's gate ([[a-time-trial-every-six-weeks]]) | inbox · Telegram · push | the dashboard, where the athlete says whether the run was all-out |
| `easy_too_hard` | an ingested run from the current week, once per week per state: when one more hot easy day would cost next week a quality session, and when it does; and `plan:lock-next-week` on Sunday evening once it is settled. Each names the run and its minutes over the cap, next week's session and whether it can come back ([[plan-periodizer]], "A week run harder than it was written") | inbox · Telegram · push | the plan |
| `plan_change` | ingest's background rebuild changing a session still ahead this week: its type, hard minutes or pace band, once per session ([[plan-periodizer]], "A changed session says so"); and, once a week, a step in the week's volume or a time trial in it ([[a-volume-step-is-told-once-a-week]]) | inbox · Telegram · push | the plan |
| `test` | the "send test notification" button | inbox · Telegram · push | the dashboard |

**`plan_clamp` is the one inbox-only kind.** A step-down used to exist only while the plan page
still rendered it: [RestClampRecorder](../../app/Services/Run/Plan/RestClampRecorder.php) already
wrote the outcome so compliance could grade the day the athlete was actually set, and that write is
now also where they are told. Its guards make it the one place that fires once per athlete per day,
so the row inherits that dedupe rather than adding its own, and a ceiling that recovers later does
not delete what was already said. A recorded ease is the day's session ([[the-eased-session-leads]]), not an alarm, and the
briefing path records it at 00:01, so a lock screen is the wrong place for it — and
`notifications_enabled`, which enumerates what it governs, does not name it either. Shared daily-briefing
side effects (the 00:01 kickoff and hourly catch-up replay) record new clamps and send their
notifications, before any run that day. The ingest
listener records no clamp, so fatigue reached after training
sends no clamp notification. After a run, a clamp still shown on an uncredited today keeps its
recorded assessment and the line built from it; ingest does not regenerate it.

The body is the clamp's own explanation: the rule-based line that
[[the-clamp-line-is-rule-based]] builds from the clamp's reason codes, and otherwise the templated note
that [[the-clamp-explains-itself]] keeps as a permanent floor for a day with no clamp left to explain.

**`race_tomorrow` claims on the race row.** `race:remind` sweeps active race goals whose
`race_date` is tomorrow ([RaceRemindCommand](../../app/Console/Commands/Run/RaceRemindCommand.php))
and, before notifying, claims each one with an atomic conditional update that copies `race_date`
into `reminded_for_date` only while that column is null or holds another date
([claim](../../app/Console/Commands/Run/RaceRemindCommand.php)). A re-run for the same date, or a
second run racing the first, updates no row and says nothing, while a race moved to a later date is
reminded again the evening before its new date. A dispatch that throws clears the column, so the
next run sends, the same claim-then-release as `streak:remind`. It runs every hour from 18:00 to
21:00, so a deploy or restart over 18:00 still reminds that evening, before the 22:00 quiet hours.
The body says the race and its distance, repeats the plan's own taper rest when today is one, and
ends on the single practical thing left to do that evening; there is no narrator behind it and no
hype in it.

**`race_outcome` asks, it does not assume.** `race:ask-outcome` runs every hour from 09:00 to
21:00 and notifies each athlete whose race was yesterday and whose outcome is still `pending`
([RaceOutcomeAskCommand](../../app/Console/Commands/Run/RaceOutcomeAskCommand.php)), claiming
each race for its date the same way through its own `outcome_asked_for_date` column
([claim](../../app/Console/Commands/Run/RaceOutcomeAskCommand.php)).
A passed date is not participation, so the copy is neutral and says nothing is counted until the
athlete answers. When the race moves to a new date the unread row for the old one is marked read, an
ask still on its way is dropped, and the new date is asked about in its turn
([[a-new-date-within-a-week-reopens-a-closed-race]]). The demo account and athletes with the master
switch off are never asked.

**`strava_disconnected` and `intervals_icu_disconnected` are the kinds the master switch does not govern.** Until it notified, the
only surface that admitted a dead grant was the empty-runs hero, a screen an athlete with runs on
the dashboard never sees, so their history just stopped growing with no page saying why.
`notifications_enabled` names what it covers in its own Settings description (the story, the recaps,
the morning briefing, the fitness-improved word, the time-trial check, the hot-easy-run warning, the plan-change word, the race heads-up and outcome
check-in, the nudge), all of it content Temari initiates; this is the app reporting that something
the athlete wired up broke. The per-channel mutes still apply, because those answer *where* rather than
*whether*.

It fires from [markRevoked](../../app/Models/StravaConnection.php) itself rather than from the
eight call sites that revoke, so it is one send per revocation rather than one per failing call.
That count is a DB-level claim (`whereNull('revoked_at')->update(...)`), not just the in-memory
check: no lock covers every caller, so two failing jobs can each be holding an active copy of the
row, and only the update that flips `revoked_at` notifies. The dedupe key is the revocation instant,
so a later reconnect-then-revoke is its own row. An account deletion revokes silently.

## The prop shape

There is no listing API. The page is a normal Inertia page
([InboxController](../../app/Http/Controllers/InboxController.php)) because the inbox is a
destination with its own URL, not a widget that polls: a push tap has to land on it cold, and
`unreadNotifications` already rides on every page as a shared prop
([NotificationProps](../../app/Services/Inertia/NotificationProps.php)).

`notifications`, `shown` and `hasOlder` ship behind `Inertia::defer()`, so the hero paints before the
window is queried and the rows arrive in one follow-up request; only `focusId` is instant. The three
are built together by one memoized loader
([InboxController](../../app/Http/Controllers/InboxController.php)), since `hasOlder` is a fact
about the same query that produced the rows.

Rows arrive **flattened**, not as the stored `payload` blob. The controller lifts out the deep
link and the replay handles ([InboxController](../../app/Http/Controllers/InboxController.php))
so the page never reads untyped JSON, and the shape is a declared TypeScript interface
(`InboxItem` in [types/inertia.ts](../../resources/js/types/inertia.ts)) rather than
`Record<string, unknown>`. `created_at` ships as `toIso8601String()` — a true instant with its
`+07:00` offset, so the frontend reads it with `formatRelativeId`
([pace.ts](../../resources/js/lib/pace.ts)) and never with the naive wall-clock parser the
Strava dates need.

The list is a **growing window**, not a pager. The first request ships 20 rows
([InboxController](../../app/Http/Controllers/InboxController.php)); each "load older" press
asks for `?shown=` twenty more and the server also says whether anything sits behind what it sent,
so the button hides itself at the end. The requested size is snapped up to the page step and capped
([InboxController](../../app/Http/Controllers/InboxController.php)), so a hand-typed `?shown=`
cannot ask for an unbounded scan. Retention is undecided and nothing prunes the table, so the window
is what keeps an old account's inbox usable without deciding how long a record lives.

## Quiet hours

From 22:00 up to 04:00 WIB nothing new appears here: a notification triggered in that window is
held before its inbox row is written, alongside its push and Telegram sends, and the night's rows
arrive together at 04:00, oldest first, each written once
([[quiet-hours-hold-every-notification]]). The demo's inbox rows are held the same way. Only the
manual test notification lands at once. A released row keeps the notification's id, so its
fallback dedupe key is the same on a replayed release.

## Push expiry

Every web push sets its own `TTL`, counted from the moment it is actually sent, so a phone that
comes back online late never receives a stale one (the library default is four weeks). A push
released by quiet hours therefore gets its full TTL. The app clock (WIB) defines the day edges.

| Push | TTL | Topic |
|---|---|---|
| briefing | end of the briefing's day | `briefing` |
| race tomorrow | 06:00 on race day | none |
| streak reminder | Sunday 23:59 | `streak` |
| post-run, weekly and monthly recaps, race outcome | 3 days | none |
| plan change | end of the changed session's day | none |
| plan week | end of the week | none |
| Strava disconnected | 7 days | none |
| test | 1 hour | none |

A deadline already past clamps to one second. A `Topic` makes a newer briefing or streak push
replace an undelivered older one. The TTLs are set in each notification's `toWebPush()`, for
example [MorningBriefingNotification](../../app/Notifications/MorningBriefingNotification.php).

## Deep links, not replays

Both celebration replays were cut: the card-reveal modal and its `api.cards.*` endpoints, and the
accessory-unlock takeover. Rows are now a record and a deep link, nothing more. Every row's only
action is the link into the page the notification was about, which is the same URL its web push
already carried — a full-bleed overlay over the row itself is the row's one accessible link
([InboxRow](../../resources/js/components/inbox/InboxRow.tsx)), named for the row's title
rather than a separate visible "open" affordance. It marks the row read on click.

**Every kind carries that link.** It is whatever the producing notification put in
`payload['url']` — the controller computes nothing — and a test send used to put nothing there, so a
test row rendered with no way in at all. It now points at the dashboard. Rows recorded before that
stay non-navigable; nothing backfills them, since the payload is the record of what was sent.

A row's rarity badge, when it carries one, is read straight out of the stored payload
([InboxController](../../app/Http/Controllers/InboxController.php)); the read-side lookup that
rated an unlock row against the unlock catalog went with the catalog. A **post-run** row carries its
run's distance and elapsed time, looked up over the whole window in one query
([InboxController](../../app/Http/Controllers/InboxController.php)), which is what the row's
distance/pace stat chips render.

## Grouped sections and the time toggle

Rows render grouped into **today / this week / earlier**
([inboxBuckets.ts](../../resources/js/components/inbox/inboxBuckets.ts)), a pure client-side
grouping over whatever rows the window holds, no backend shape change. The "this week"
boundary is Monday-start, matching the backend's own week convention (`startOfWeek(Carbon::MONDAY)`,
e.g. [Periodizer](../../app/Services/Run/Plan/Periodizer.php)) rather than a locale default.
Both boundaries come from the shared server `today`, never the device clock: `created_at` is
serialized in the app timezone, so its leading date is the server's calendar day, and
[`bucketOf`](../../resources/js/components/inbox/inboxBuckets.ts) compares that date with
`today` and with `today`'s Monday.

Tapping a row's timestamp toggles it between relative (`formatRelativeId`) and absolute
(`formatAbsoluteId`) display, per row, client-only state.

"Load older" is a real server round-trip, not a client-side reveal: it re-requests the page with a
wider `?shown=` and Inertia refetches only the list props, `preserveScroll` keeping what has already
been read where it was.

## Read state

Reading is per-row and idempotent: opening a deep link or replaying a celebration POSTs to
[NotificationReadController](../../app/Http/Controllers/Api/NotificationReadController.php),
which is scoped through the user's own relation. The page marks the row read optimistically and
reloads only `unreadNotifications`, which is what the bell in
[MobileTopBar](../../resources/js/components/MobileTopBar.tsx) renders. A "mark all read" control in
the page header, shown only while something is unread, POSTs to
[NotificationReadAllController](../../app/Http/Controllers/Api/NotificationReadAllController.php)
instead, which marks every unread row for that user in one query
([InboxNotification::markAllReadFor](../../app/Models/InboxNotification.php)) and reloads the
same `unreadNotifications` prop.

The same prop puts a dot on the Today tab
([MobileBottomNav](../../resources/js/components/MobileBottomNav.tsx)). On mobile the bell sits
in a header a runner glancing at their dashboard after a run need never scroll up to, and a four-tab
bar has no fifth slot to give the inbox. A dot rather than a count, and decorative rather than
announced: the bell is the labelled, actionable control, and this tab does not open the inbox — it
is a reason to look up, not a second way in. It carries the *unread dot's* own token rather than the
bell badge's: `ember-deep` is a fixed-identity fill built to sit under `text-cream`, and bare on the
pill it falls under 3:1 on the dark ground, while `icon-accent` — what
[InboxRow](../../resources/js/components/inbox/InboxRow.tsx) already dots an unread row with —
is ground-reactive. On the active tab's lime pill the dot takes the text color, so it still shows.

`/inbox?item={id}` is the per-row deep link. The controller widens the window far enough to contain
that row ([InboxController](../../app/Http/Controllers/InboxController.php)) so the target is on
screen even when it sits well behind the first twenty, and arriving on a row counts as reading it.

## App-icon badge

The installed app's icon badge shows the same number as the bell: the server's unread count, with no
second copy kept anywhere. [appBadge](../../resources/js/lib/appBadge.ts) applies the
`unreadNotifications` prop on every visit, clears the badge on a guest page so signing out leaves none,
and reloads that one prop whenever the app comes back into view, so a read made on another device shows
up. The service worker ([public/sw.js](../../public/sw.js)) sets the badge only from the `data.unread` a
push carries. A tap or a swipe-away never touches the badge, because the tray is not the inbox.

Each push also names its own row in `data.inbox_id`
([AppendsUnreadBadge](../../app/Notifications/Concerns/AppendsUnreadBadge.php)). Tapping the push opens
its URL with `?read={id}`, and [MarkPushedInboxRowRead](../../app/Http/Middleware/MarkPushedInboxRowRead.php)
marks that row read before the page renders, so the badge drops in the same response. A push built
before its inbox row was written, or the briefing (which has no row), carries no id and only navigates.

## Empty inbox

An empty inbox is a normal state, not a failure: a new account has nothing yet, and a backfill can
take a while to produce the first notifiable analysis. The empty state says the inbox fills itself
and asks the user for nothing.

The public demo is **not** one of those cases. Its seed's no-LLM wrapper suppresses the notification
fan-out along with the job dispatch, so nothing there is *sent* at all — instead `demo:seed` writes
the demo's inbox rows straight to the table, one weekly recap, one monthly and one post-run, so the
page shows all three of its buckets and three distinct kinds. The routing rule still holds for
anything the demo did send ([[demo-notifications-are-inbox-only]]).

## The one push with no row behind it

`briefing:morning-push` pushes today's already-generated briefing an hour before the athlete's run
history says they usually start on that weekday, or at the time they set in Settings
([MorningBriefingPushCommand](../../app/Console/Commands/Notifications/MorningBriefingPushCommand.php)),
and writes **no inbox row at all**
([MorningBriefingNotification](../../app/Notifications/MorningBriefingNotification.php)). It is
the one deliberate exception to "the inbox is the record of everything Temari sent": the briefing is
already on the dashboard, so a row of it would record nothing new, and what the push adds is the
timing. It generates nothing either — a briefing row that is not `done` is skipped rather than
narrated. See [[the-briefing-arrives-when-you-run]] and [[the-briefing-arrives-an-hour-before-you-run]].

## See also

[[inbox-is-an-always-on-channel]] · [[telegram-notifications]] · [[streak-reminders]] · [[gamification]]
