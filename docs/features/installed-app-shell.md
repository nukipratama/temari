---
title: Installed app shell
description: What makes Temari feel native once it is on the iOS Home Screen — edge-to-edge status bar, launch image, top bar with back button, touch feel, install and shortcuts
tags: [feature, pwa]
status: living
reviewed: 2026-12-23
code_refs:
  - resources/views/app.blade.php
  - public/manifest.webmanifest
  - resources/js/components/MobileTopBar.tsx
  - resources/js/components/MobileBottomNav.tsx
  - resources/js/lib/navigationMemory.ts
  - resources/js/lib/pendingTab.ts
  - resources/js/lib/pushSlide.ts
  - resources/js/lib/pushStack.tsx
  - resources/js/lib/warmPushStack.ts
  - resources/js/hooks/useTabSkeleton.ts
  - resources/js/hooks/useViewTransitions.ts
  - resources/js/components/run/RunShowSkeleton.tsx
  - resources/js/components/race/RaceSkeleton.tsx
  - resources/js/components/history/HistoryNav.tsx
  - resources/js/pages/Activities/useMonthReload.ts
  - resources/js/components/ui/Overlay.tsx
  - resources/js/hooks/useOverlayHistory.ts
  - resources/js/hooks/usePullToRefresh.ts
  - resources/js/components/PullToRefresh.tsx
  - resources/js/components/PullToRefreshGesture.tsx
  - resources/css/app.css
  - scripts/build-splash-screens.php
  - resources/brand/build-og.mjs
  - resources/js/lib/installPrompt.ts
  - resources/js/lib/chunkRecovery.ts
  - resources/js/lib/haptics.ts
  - resources/views/partials/boot-shell.blade.php
  - public/sw.js
---

# Installed app shell

Temari is built to be added to the iOS Home Screen and run standalone. That mode
removes all browser chrome, which takes away things the app then has to provide
itself. This note covers the pieces that only matter once installed; the visual
language they use is in [[design-tokens]], and the shell's structure is in
[[dashboard]].

The install is required for web push only on iOS and iPadOS, where
[`isIos()`](../../resources/js/lib/webPush.ts) (which also recognises iPadOS Safari
posing as a touch-enabled Mac) gates the Home-Screen explainer in
[PushNotificationToggle](../../resources/js/components/PushNotificationToggle.tsx).
Android and desktop browsers subscribe from a tab.

## The status bar is iOS's again

The app asks for `apple-mobile-web-app-status-bar-style: default`
([app.blade.php](resources/views/app.blade.php)) — the last value that gets a
plain system bar rather than a composited one. iOS 26.1 took this region away in
stages: under `black-translucent` it stopped honouring the translucency and
painted its own material over the strip, and `black` made that material lighter
without opting out of it. `default` costs the dark bar — the system's own reads
as a pale band above the app on the dark ground — and that is the deliberate
trade for it not being blurred.

The style cannot vary per colour scheme, so it is one choice for both grounds.

**This is only ever verifiable on a device.** The blur does not reproduce in a
desktop browser at any viewport, at any emulated safe-area inset, because it is
iOS's own art rather than anything the page draws. What *can* be reproduced
locally is the layout: Chromium's CDP `Emulation.setSafeAreaInsetsOverride`
makes `env(safe-area-inset-top)` resolve to a real value, so an iPhone 13
(390x844, inset 47px) can be driven headless in the Sail container and
screenshotted. Every layout question about this strip should be settled that way
before anything ships.

### Six wrong turns, recorded so they are not repeated

Every one of these was reasoned from the spec, and every one was wrong on device:

- Pinned `theme-color` to the header's cream. iOS does not use
  `theme-color` for the standalone status bar at all — only Android/Chrome does,
  for its toolbar.
- Declared `color-scheme: light`, on the theory that a Dark Mode device
  made the UA render its own strip dark. Worth keeping for form controls and
  scrollbars, but the band survived a fresh install.
- Switched to `black-translucent` — the right mechanism at the
  time — then assumed the documented "forced white glyphs" behaviour and painted
  a dark backing for them: first a navy `MobileTopBar`, then a fading
  `StatusBarScrim`. The glyphs rendered **dark**, so that backing was itself the
  band being reported.
- Deleted the scrim and left the region unpainted. Correct until iOS 26.
- Read Safari 26's "chrome colour comes from the topmost element"
  rule as the cause of a new grey haze and reinstated an opaque scrim. It changed
  nothing, which was misread as proof that iOS composites over our content.
- Concluded from that the region was unconditionally iOS's and deleted
  the scrim again. It was right that `black-translucent` was broken and wrong
  that the region is always iOS's — see the installer split below.

The blur that started all of this was never ours. That was finally established
not by another theory but by a control: the same stylesheet, at the same
viewport and the same emulated inset, renders the strip sharp in headless
Chromium, and the blur is present on device even with nothing behind the chips.

### The strip was not recoverable before iOS 27.3, so nothing textured goes in it

The blur was iOS's own and there was no opting out. `black-translucent` stopped
being honoured, `black` only lightened the material, and `default` changed
nothing — all three were tried on fresh installs from both Safari and Chrome.
It was a known WebKit regression in standalone PWAs with no published workaround;
the community technique (a fixed overlay above the viewport carrying a
`backdrop-filter`) was itself broken, its author noting that "the fixed overlay
positioned outside the viewport no longer renders under the status bar".

What works is not fighting the effect but removing what it feeds on. The blur
was only ever objectionable because *page text* passed through that strip, and
text was there because `MobileTopBar` floated: content scrolled underneath it and
showed through the gaps between the pills. **The bar no longer floats.** It sits
in normal flow, reserves its own space, and scrolls away with the page, so
nothing is pinned over that region and the only thing left up there is flat
background — which blurs to flat background.

`AppShell` therefore carries no clearance padding any more; the bar's own box is
the spacing. The bar shares `PageContainer`'s column rather than running
full-bleed, because in flow it sits directly above the content and chips pinned
to the screen edges of a 2560px display would read as belonging to nothing.

**iOS 27.3 no longer draws the blur.** From iOS 26 to 27.2 an opaque 16px bar in
`app.blade.php` covered the strip. On 2026-12-23 it was hidden on an iPhone
running 27.3, the top edge stayed clear on both grounds, and it was removed. An
iPhone on an older iOS shows the blur again until it updates.

`StatusBarScrim` is gone for good. It covered only `env(safe-area-inset-top)`,
and across three attempts it never once demonstrably painted on device.

The check that finally made this tractable: the layout half reproduces locally.
Chromium's CDP `Emulation.setSafeAreaInsetsOverride` makes
`env(safe-area-inset-top)` resolve for real, so an iPhone 13 (390x844, inset
47px) can be driven headless in the Sail container and screenshotted. That is
what proved the stylesheet renders the strip sharp, and therefore that the blur
was never ours. The blur itself reproduces nowhere but a device.

The lesson, eight attempts deep: **nothing about this strip can be settled from
the spec.** Reproduce the layout locally, and search whether someone has already
hit it before theorising.

`pt-[max(1rem,env(safe-area-inset-top))]` on the mobile top bar and on
`BareShell` keeps its floor when the inset collapses to 0, and still clears the
notch if a future iOS hands the pixels back.

The top is not the only edge. In landscape the notch takes a *side*, so both
shells also carry `env(safe-area-inset-left/right)` on their outermost box
([AppShell.tsx](resources/js/layouts/AppShell.tsx),
[BareShell.tsx](resources/js/layouts/BareShell.tsx)) — one place rather than on
each gutter, since the top bar and `PageContainer` sit inside it and inherit the
inset. `MobileBottomNav` is `fixed` and therefore outside that flow, so it
insets itself on all three edges. `<main>`'s clearance for that nav adds
`env(safe-area-inset-bottom)` to its 7rem, so the last row of content clears the
home indicator the way the no-nav branch beside it already did.

## The mobile top bar, and its back button

[MobileTopBar](resources/js/components/MobileTopBar.tsx) is on **every** page.
It was once briefly scoped to Me on the argument that a decorative brand mark and
an ambient sync chip did not justify permanent space on a phone. That
under-weighted the sync chip: Strava freshness is time-sensitive and `revoked`
is an actionable failure, so hiding it on the profile tab made a broken
connection invisible until the user visited a tab they had no reason to open
*because* nothing was syncing. It also quietly undid an earlier change that had moved
Settings and Log out into the avatar menu precisely so account actions were
reachable everywhere.

On a **pushed** screen the brand mark gives way to a back button — roots show
identity, pushes show a way out. Which screens count is decided in
[nav.ts](resources/js/lib/nav.ts), by Inertia page component rather than by URL
prefix: exactly five components carry the bottom nav (Today, Plan, Race, Trends,
History — Race lights the `plan` tab, being a sub-page of Plan), and **everything
else routed through `AppShell` is pushed**. That inversion is what moved Profile, Settings, Inbox and activity
detail onto the back-chevron treatment. Race keeps the nav and still takes the chevron, to Plan, in place of
the wordmark, and slides like a pushed screen.

**A page's name shares the bar's row** beside the back chevron. A page without a hero uses
[PageTitle](../../resources/js/components/ui/PageTitle.tsx) for it, at every width; a run, Race and Profile
lift their hero's heading there on a phone (`.hero-bar-row` in [app.css](../../resources/css/app.css)) and keep
it in the card from 900px. With a banner above the page the name stays in the page.

Two details worth keeping:

- **Back is a real `<Link href>`, never `history.back()`.** An in-app run visit
  returns to its recorded internal route and scroll position. A notification
  or direct deep link opens `/activities/{id}` cold, so Back keeps the fixed
  History destination.
- **One back affordance, at every width.** The bar is no longer `lg:hidden`, so
  the in-page `BackLink` that used to cover desktop on pushed pages is gone —
  the topbar chevron is the only way out, on every viewport.

`MobileTopBar` is selected by `data-testid` in tests rather than by tag, a habit
from when a second `<header>` (the deleted desktop `TopNav`) existed.

## Launch image

Without `apple-touch-startup-image` iOS holds a white screen until first paint.
The set is generated by
[build-splash-screens.php](scripts/build-splash-screens.php) (Imagick — the Sail
image ships no GD) into `public/splash/`, and linked per device size at
[app.blade.php](resources/views/app.blade.php). Regenerate after
changing `temari-mark.svg` or either ground's `--color-background`.

**Two sets, one per ground.** The images used to be a single cream set built on
a `#F5F0E4` that no longer exists as a token, from an icon that predates the v1
mark — so on the default dark ground a cold launch flashed a stale logo on a
colour the app never paints. Each device size now has a `dark` and a `light`
image, selected by an extra `prefers-color-scheme` condition on the same media
query. That follows the OS rather than the `temari-theme` key the head script
reads, so a user who overrode the ground in Settings still gets the OS-matching
image; the alternative is one fixed ground that is wrong for everyone on the
other one.

**The mark is drawn, not composited from the app icon.** The first version of
this pasted `icon-512.png` onto the ground, and that file carries its own
`#171f28` plate ([temari-app-icon.svg](resources/brand/logo/temari-app-icon.svg))
— a visible square against sky-deep, and an inconsistent dark tile against
cream. The generator now rasterises
[temari-mark.svg](resources/brand/logo/temari-mark.svg) through Imagick's RSVG
delegate with a transparent background and composites the bare strokes, swapping
only the base-stroke colour per ground (cream on sky-deep, sky on cream — the
lead stroke is lime on both). Geometry still comes from the single SVG the
in-app `TemariMark` draws.

Because there is no plate, each ground takes the background it actually paints,
so first launch does not step colour on either.

`public/manifest.webmanifest` is a different consumer: Android composites the
*manifest* icon — plate and all — onto `background_color`, and it has no way to
vary by scheme. It therefore pins `#171f28`, the plate colour, which is what
keeps that composite seamless; `theme_color` is pinned to the dark value too. The
`theme-color` meta *can* vary, and ships one per ground.

[AppLayoutAssetsExistTest](tests/Unit/Architecture/AppLayoutAssetsExistTest.php)
expands the blade's device table across both grounds, so a missing image in
either set fails the suite.

The launch image only buys time; what happens *after* it is dismissed matters
just as much. The web fonts used to come from a Google Fonts stylesheet, so a
cold standalone start handed the first paint to a third-party origin on a
connection the app has no say over — the one moment where that cost is most
visible. They are self-hosted now
([fonts.css](resources/css/fonts.css)), fingerprinted into `/build` and served
from the same origin, immutable, as everything else. See [[design-tokens]].

## Cold launch

Measured on 2026-10-28 against production through Cloudflare, as the demo account
under mobile emulation, the server spends about 50 ms building Today: most of the
~240 ms to first byte is the tunnel, and the rest of a cold open is the JavaScript.
With an empty HTTP cache the app mounts after roughly 1.1 s on 4G and 2 s on slow
4G; with it cached, about 0.3 to 0.5 s. Deferring Today's props was therefore not
taken, and three changes target the client side instead:

- **Boot shell.** For a signed-in athlete,
  [boot-shell.blade.php](resources/views/partials/boot-shell.blade.php) paints the
  top bar, tab bar and a few content blocks as skeletons straight from the HTML,
  so the launch image hands off to something app-shaped instead of a bare ground.
  `body:has(#app > *) #boot-shell` in `app.css` hides it the moment React renders.
  It is generic rather than Today's skeleton because a home-screen shortcut can open
  any tab cold.
- **Page chunk preload.** The current page's chunk is in the `@vite` list, so it
  downloads alongside the entry instead of after the entry has run (median cold load
  on slow 4G 2.54 s to 2.24 s locally).
- **Navigation preload.** [sw.js](public/sw.js) enables it on activate and answers a
  navigation with `preloadResponse`, so a launch that has to boot the service worker
  does not wait for it before the request goes out. Not measurable in a headless
  browser; it shows on a device whose worker iOS has killed.

Whether iOS keeps an installed app's HTTP cache between launches decides which of
those two cold-open numbers a phone sees, and only a device can tell.

## Social preview

`og:image` and `twitter:image` point at `public/og-default.png`, a static
1200x630 card generated by
[build-og.mjs](resources/brand/build-og.mjs) — colors from the same
`build-tokens.mjs` the stylesheet uses, mark geometry read straight out of
[temari-mark.svg](resources/brand/logo/temari-mark.svg), and text rasterised
through librsvg against the fonts the dev image installs. The per-card page ships
its own tags on top of these.

Nothing in a `<head>` fails loudly when its target is absent, so
[AppLayoutAssetsExistTest](tests/Unit/Architecture/AppLayoutAssetsExistTest.php)
resolves every `asset()` call in the layout and asserts the file is on disk. It
also counts the calls it resolved against the calls present, so a reference it
cannot parse fails the suite instead of dropping out of the sweep.

## Floating top bar

The bar's controls (the wordmark or back button on the left, the gear, bell and
avatar on the right) sit bare on the page: no pill, glass or ring, a 44px tap
area each, and a 32px avatar whose edge lines up with the content column. The
*floating* half is gone — see above; the bar is in normal flow and scrolls away,
which is what stopped content passing under the iOS status bar. A page that opens
on a color block wraps it in `.page-hero`
([app.css](../../resources/css/app.css)), which on a phone pulls the block up
behind the bar and the status bar, with the controls drawn over it; from 900px
the block sits in the column under the bar.

The bar lives in the layout and the block in the page, so `.top-bar` in the same
stylesheet reads the block's `data-tone` with `:has()` and sets the `--bar-*`
colors the logo, icons, unread badge, avatar and focus ring draw in. It applies
under the conditions the block is pulled up on, so a page without a block, a
banner above the block and any width from 900px keep the page's own colors. It
skips a page that is still mounted but `hidden` behind its loading skeleton. A
new block tone needs a rule there;
[topBarTone.test.tsx](../../resources/js/test/topBarTone.test.tsx) fails until it
has one.

`AppShell` no longer reserves clearance for the bar at all. `MobileBottomNav` is a floating glass
pill above the home indicator, with all four tabs named and a lime glass capsule
around the open one.

## Edge-swipe back

There is none. A custom left-edge gesture shipped here and was removed: it drove
the content region on two fixed timers that nothing coordinated with Inertia's
page swap, so a committed swipe could leave the incoming page under a
still-animating or already-cleared transform. The top-bar chevron is the only
back affordance in standalone, which is why every pushed screen carries one.

## Touch feel

Three things carry it, and all three are invisible on a desktop browser:

- **Press feedback.** `.pressable` ([app.css](resources/css/app.css)) is the only
  touch confirmation the app has, because the global tap highlight is turned off.
  It also scopes `touch-action: manipulation`, which drops the ~300ms
  double-tap-zoom wait on controls while leaving pinch zoom intact on content.
  A stray comment terminator silently deleted this entire rule from the compiled
  CSS until it was fixed — every control in the app was dead to the touch
  in production and nothing failed. `resources/js/test/cssIntegrity.test.ts`
  guards against a repeat, since CI runs vitest but never a bundle build.
- **16px form controls.** Safari force-zooms the page on focusing any control
  under 16px and does not zoom back out. Scoped to `(pointer: coarse)` so
  desktop keeps its denser type. This is load-bearing, not a style choice.
- **Overlays.** Every app overlay rests on
  [Overlay](resources/js/components/ui/Overlay.tsx), Base UI's modal Dialog,
  which owns the focus trap and return, the scroll lock, stacking and the
  Escape/outside-press dismissals. Confirmations (`TemariNudgeModal`) are a
  [Sheet](resources/js/components/ui/Sheet.tsx) below `md`, the primary
  action in thumb reach, and a centered card from `md` up.
  [useOverlayHistory](resources/js/hooks/useOverlayHistory.ts) gives each open
  overlay one history entry, so Android/browser Back closes only the topmost
  overlay and never reaches Inertia or the contextual back. Closing by button,
  Escape or backdrop pops that entry again, and a visit that does not preserve
  state pops every entry before the new page is pushed. Pops go one at a time,
  and an overlay opened during one waits for it before it gets its entry. A page
  with unsaved changes ([[settings]]) holds an entry that stays through Back, so
  Back asks before the page is left. Only
  [Sheet](resources/js/components/ui/Sheet.tsx) has a drag grip, and a draft
  lives in its caller's state, so dismissal never asks to discard it.

Tapping the active tab while scrolled moves to the top. At the top, it resets to
the tab's default: Plan clears its selected day, History's list clears filters,
and the calendar returns to the current month.

Tab routes and scroll positions, plus Plan's selected day, are remembered in
`sessionStorage` while the app stays open. A new app bootstrap starts with fresh
saved state; explicit query URLs still open their requested view.

A tap on any *other* tab lights that tab at once. The highlight used to be
derived from `usePage().component` alone, so it did not move until the server
answered — a native app moves it on touch-up, and the wait was the loudest tell
the app had. The tap arms [pendingTab](../../resources/js/lib/pendingTab.ts),
which turns pending when Inertia's `start` event fires for a full GET visit to
that tab's path, and clears when that same visit's `finish` fires, however it
ended. A second tap interrupts the first visit, whose `finish` clears it just
before the second `start` sets the new tab. Async and partial reloads (AI
polling, `router.reload()`) neither consume a tap nor show anything. So a
cancelled or failed visit cannot strand the highlight. `aria-current` stays on
the real page throughout: the guess is visual only, and a screen reader is
never told it is somewhere it is not.

The same pending state swaps the page for **the destination tab's skeleton**.
`AppShell` renders it in `main` (marked `aria-busy`) and hides the current page
rather than unmounting it, so a cancelled or failed visit brings it back with
its state. [useTabSkeleton](../../resources/js/hooks/useTabSkeleton.ts) shows
it only while the tapped-from page is still the one rendered. The real page
therefore replaces it in the same commit Inertia swaps in, inside the route
cross-fade. It also scrolls to the top while the skeleton shows, and back to
where the reader was if the visit ends on the same page. Each skeleton keeps
its page's real static header and reuses the fallbacks that page shows while
its deferred props load (`TrendsSkeleton`, `PlanSkeleton`, `HistorySkeleton`,
`RaceSkeleton`, `TodaySkeleton` under `resources/js/components/`), so the first
response causes no jump. Today has no deferred fallback, so its shapes
approximate the hero, the week and one card, and the hero waits in the dark tone
until the day's color is known; Plan's weeks arrive with its first response, so `PlanSkeleton`
approximates them the same way. A tap on the current tab never shows one, except on a sub-page
such as Race, where it leaves for the tab's root (Race lights Plan, so a Plan
tap there shows `PlanSkeleton`).
On a phone the same state also carries a push into a pushed screen and the pop
back to its parent, with that screen's skeleton (`RunShowSkeleton`,
`InboxSkeleton`, `ProfileSkeleton`, `SettingsSkeleton`) or the parent tab's;
see [Pushed screens slide on a phone](#pushed-screens-slide-on-a-phone).

Two visits besides a tab tap arm the same state. The feed/calendar pill
([HistoryNav](../../resources/js/components/history/HistoryNav.tsx)) arms the
history tab when the other half is tapped, so `HistorySkeleton` draws that half
from the visit's `?view=`. And any GET visit into `/race`, from wherever the link
is (Plan, Home's outcome prompt, Trends' race line),
turns pending under the `plan` tab with no tap: `pendingTab` reads the page on
screen from `useTabSkeleton`, and `AppShell` renders `RaceSkeleton` for an href
on `/race` instead of the plan tab's. A visit to `/race` from Race itself shows
nothing. Calendar's month prev/next are partial reloads, which never
show a tab skeleton; [useMonthReload](../../resources/js/pages/Activities/useMonthReload.ts)
instead swaps the consistency line, month recap and grid for their placeholders
while a visit that reloads the month props is in flight. Under reduced motion
the shapes are static, through the `.skeleton` rule in `app.css`.

A committed write through [usePendingPost](../../resources/js/hooks/usePendingPost.ts)
ends in [hapticCommit](../../resources/js/lib/haptics.ts), one short pulse. It is an
Android nicety only: iOS Safari has no `navigator.vibrate`, so the call is a no-op on
the primary device, and nothing may depend on it.

## The route cross-fade

Real navigations cross-fade through the **View Transitions API**, and the
cross-fade is not hand-rolled (the phone's push slide below is): Inertia's own `Page.swap()` wraps the component swap in
`document.startViewTransition()` whenever a visit carries `viewTransition`, and
already declines on a browser without the API and on a hidden tab. That option
is per-visit and defaults to false, so
[useViewTransitions](../../resources/js/hooks/useViewTransitions.ts) only
decides which visits earn one.

Under a fine pointer, one visit earns a named transition on top of that. A History run row
([RunListRow](../../resources/js/components/run/RunListRow.tsx)) passes
[morphRunCard](../../resources/js/lib/runMorph.ts) as its link's
`viewTransition`, which gives the row and, once the run page has mounted, its
hero ([RunHero](../../resources/js/components/run/RunHero.tsx)) the same
`view-transition-name`, so the row morphs into the header. Both ends carry
`data-run-morph`, `app.css` runs the `.run-morph` class at 280ms against the
page's 180ms, and the names are cleared when the transition finishes.

### Pushed screens slide on a phone

Under a coarse primary pointer (the split `PullToRefresh` and the 16px controls
already use), opening a pushed screen slides like an iOS navigation push, and
going back slides it out. `navDirection` in
[pushSlide.ts](../../resources/js/lib/pushSlide.ts) decides: a visit to the screen's back
target (where its chevron goes, a run's being the tab or record page it was opened from) is a
pop; any other visit to a pushed screen is a push, from any screen, so the bell
from Plan, the avatar menu from any tab and a run from Inbox all push. Everything
else, a tab switch included (even one that reopens Race), keeps the cross-fade, and so does a GET visit that
stays on the same path, such as a pull-to-refresh reload.

All of it lives in a lazy chunk, [pushStack](../../resources/js/lib/pushStack.tsx),
so none of it weighs on any page's first paint. The coarse-only pull-to-refresh
gesture asks for it through
[warmPushStack](../../resources/js/lib/warmPushStack.ts), which loads it once the
browser is idle, never under Data Saver; a desktop never loads it. Until it has
loaded, a push or pop fades as it always did, with no skeleton and no hold.

The slide starts on the visit's Inertia `start`, not on the swap, so the screen
answers the tap rather than the server. The chunk listens for `start` itself and
makes the swap to the destination's skeleton the update of a view transition,
through `showPending` in [pendingTab](../../resources/js/lib/pendingTab.ts);
`startSlide` sets `data-nav-slide` on `<html>` for its length, which picks the
push or pop keyframes in `app.css`. While the skeleton shows, the chrome is the
destination's: `MobileTopBar` draws its back chevron (pointed at the origin the
page will record) or brand mark, and `MobileBottomNav` leaves or returns. The
same `start` listener takes the view transition off the visit, after every
`before` listener has granted it, so the page replaces its skeleton in place,
inside the slide's live new frame if the slide is still running. A cancelled or failed
visit skips the slide and hands the page back the way a tab skeleton does. A
History row's morph is dropped for that push.
`RunShowSkeleton` holds the effort picker's space under the splits unless the tapped History row
says the run already has a saved effort: the feed ships that as
`has_perceived_effort`, never the score, and the row carries it as
`data-effort-saved` for the chunk to read on the tap.

Browser back and forward never reach `start`: Inertia restores the page from
history state on `popstate`, with no request.
[slideHistoryTraversals](../../resources/js/lib/pushSlide.ts) catches that event
in a capture listener, starts the slide, and replays it to Inertia inside the
transition's update. Back out of a pushed screen pops and forward into one
pushes, told apart by the Navigation API's entry index; without that API only a
return to the back target slides. The destination is read from the URL, since
the history state is encrypted. A traversal the browser already animated
(`hasUAVisualTransition`) passes straight through.

Under reduced motion the skeleton still appears on the tap, with no slide.

This is not the keyed-transition approach that was removed. That attempt keyed `<main>` and animated the
new subtree up from opacity 0, which needs the old page gone before the new one
appears. A view transition snapshots the frame already on screen, swaps
underneath it, and cross-fades the two — `<main>` stays unkeyed, nothing
remounts, and there is no blank frame to be seen.

Gated on `visit.showProgress`, Inertia's own flag for separating a real
navigation from the background `only`/`except` reloads this app runs for AI
polling and card reveals. A poll tick is not a navigation and must not animate.

**This replaced the progress bar rather than joining it.** The app drew its own
thin top bar until deferred props ([[frontend-architecture]]) made pages paint a
shell immediately: between an instant shell and a cross-faded swap there is no
gap left for a bar to fill, so it only ever flashed. It is deleted, along with
its motion variants, and Inertia's built-in bar stays off.

Reduced motion is honoured twice over, because the UA's own cross-fade is
nobody else's to gate: the hook reads the media query **at event time** rather
than on mount, so a mid-session change applies to
the next tap, and `app.css` additionally kills
`::view-transition-old/new/group` animations under `prefers-reduced-motion`. The
duration is set to 180ms — quicker than the UA default, since this replaces a
progress bar and should read as the page arriving rather than as an animation.

## Pull-to-refresh

`overscroll-behavior-y: none` stays on `html` and `body` (see the note in
`resources/css/app.css`), so the browser never reloads on its own: the app is
all-dynamic and uncached, and an accidental pull re-runs every controller. The
one refresh gesture is `PullToRefresh`, mounted once in `AppShell` around
everything below `MobileTopBar` (so `BareShell` screens never get it). The
gesture itself, `PullToRefreshGesture`, is a lazy chunk fetched only when the
primary pointer is coarse, which keeps it out of every page's first paint.
`usePullToRefresh` reads touch events only, starts only at the top of the
document, and ignores a pull that starts inside a horizontally scrollable
element or one marked `data-no-pull-refresh` (the scrubbing charts). A release
past the threshold calls `router.reload()`; a failed reload suppresses Inertia's
error modal for that request and shows a short notice in the gap. Under reduced
motion the content does not slide.

## Install, shortcuts and store screenshots

Chrome and Edge fire `beforeinstallprompt` once, early, on whichever page is open, so
[captureInstallPrompt](../../resources/js/lib/installPrompt.ts) holds it from boot and
[InstallAppSection](../../resources/js/components/settings/InstallAppSection.tsx) offers
it as a row on Settings' "the app" card. The row renders nothing while there is no offer,
which covers iOS (Safari never fires the event; the push explainer covers Add to Home
Screen there), an already-installed app, and a spent prompt. There is no install nag on
Today.

The manifest carries one shortcut per destination (Today, Plan, History, Inbox), each with
a 96px icon drawn from the glyph its tab or the bell uses, cream on the app icon's
`#171f28` plate. Its `screenshots`, narrow and wide shots of Today and Plan from the demo
account, feed Android's and desktop Chrome's richer install sheet. Retake them when either
page changes noticeably. `launch_handler` focuses an already-open window instead of
opening a second one.

## Stale chunks after a deploy

An app left open across a deploy still points at the previous build's content-hashed
chunks, which are gone. [recoverFromStaleChunks](../../resources/js/lib/chunkRecovery.ts)
turns Vite's `vite:preloadError` into a full load of the page the athlete was going to,
taken from Inertia's `start` event, so the new build loads; a non-GET visit reloads the
current page. Vite fires once per failed dependency, so the rest of that batch is
swallowed while the reload runs. A failure on the reloaded page within ten seconds is
left to surface, so a broken build cannot loop. Only a failure while a visit downloads
its page (`downloadPage`) is recovered: an idle tab-chunk prefetch that fails, offline for
instance, keeps its own quiet catch rather than forcing a reload, and a sheet, map or
chart that fails, even while a save or a visit is in flight, tells the athlete and offers
the reload (see [[frontend-architecture]]).

## Deliberately absent

- **Keyed, self-animated page transitions.** Removed and not coming
  back. Keying `<main>` tore down the whole content subtree on every visit (25
  card mounts on Collection), and the enter animation it existed to replay
  started at opacity 0 — so a navigation read as "old page → blank → fade in".
  The route cross-fade that ships today is a different mechanism entirely; see
  below.
