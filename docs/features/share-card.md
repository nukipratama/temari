---
title: Share card — one browser renderer, three print styles
description: The card a run is shared as, and the transparent stickers beside it. One SVG renderer in the browser, three card styles and five stickers the athlete picks, five run forms, two aspects, no server round trip.
tags: [feature, cards]
status: living
reviewed: 2026-12-14
code_refs:
  - resources/js/lib/card/print.ts
  - resources/js/lib/card/svg.ts
  - resources/js/lib/card/styles/parts.ts
  - resources/js/lib/card/styles/stickers.ts
  - app/Services/Run/Story/Card/CardFacts.php
  - resources/js/components/card/ShareCardModal.tsx
---

# Share card — one browser renderer, three print styles

A run's card leaves the app as a PNG the browser makes: the print in the share popup, the file the
athlete downloads or copies, and the file the native share sheet hands on are all the same blob.
The server renderer that used to own this retired — it was too slow on first open and
on every switch, and it loaded a four-core box shared with production and CI. There is still
exactly one renderer, and it now runs where the athlete is.

## The renderer

[print.ts](../../resources/js/lib/card/print.ts) composes the chosen style's SVG at the aspect's
exact pixel size, loads it into an `Image`, draws it onto a canvas and reads a PNG blob back out.
Everything the file references is inline — including the three font faces, embedded as data URLs,
because an SVG loaded through an `<img>` renders in its own document and cannot see the page's web
fonts. Nothing external means the canvas is never tainted, so `toBlob` works.

The draw waits on `document.fonts.ready` first: the styles fit their boxes by measuring, and
measuring before the faces load silently measures a fallback.

**Text is measured, not guessed.** [svg.ts](../../resources/js/lib/card/svg.ts) keeps a canvas
context for `measureText` and caches each face's advance at font-size 1, so `fitSize` steps a
figure down to exactly the room it has, `truncate` clips a label to a pixel budget, and
`joinWithin` drops a whole badge rather than half a name. The mono boxes stay exact, as they were
when they were arithmetic on JetBrains Mono's fixed advance. Below 144px a face is measured at the
size it is set, since Fraunces' optical-size axis sets it wider there than at the 1000px reference.

[CardFacts](../../app/Services/Run/Story/Card/CardFacts.php) stays on the server and is the single
reading of the run: distance at the app's own two decimals, elapsed time, pace, place, the date in
the app's `j M Y` cased up for the mono labels, and the emoji-stripped badge names. It ships with
the run page as `card.facts`, with *every* optional fact resolved — the chips live in the browser,
and dropping a fact the client can already see would cost a request to get it back.

## Styles, forms and aspects

Three styles ship and the athlete picks; none is suggested as a default.

| Style | Composition | PR | No route | Rarity escalates by |
|---|---|---|---|---|
| Broadsheet | Lime block: a full-bleed brand-lime field over a cream foot, the route in ink on the field, one huge Fraunces-italic figure straddling the fold, a mono stat row under it | Finish time becomes the hero; an ink "new best" stamp on the field | A dashed frame marked "no GPS" | The rarity word from uncommon; the route in the rarity colour between rarity edge bars on the field from epic; a rarity wash over the foot at legendary |
| Ticket | Boarding pass: a high-contrast cream pass on the dark mat, an ink band carrying the lockup, a mono hero, the route in a window, a tear-off foot whose barcode is the run's pace profile, km by km | A citrus "record pass" band | The window cancelled with a hatch and an ink "no route" band | A rarity bar under the band from uncommon, thicker at rare; from epic the band itself in the rarity colour, which replaces the bar (a PR's citrus band keeps it); a rarity border round the whole pass at legendary |
| Topo plate | Relief plate: a cream plate whose map is a lime-tinted hypsometric relief under the route, three big mono figures, a lockup foot | A round "new best" survey stamp | A flat survey grid with no relief, labelled `UNSURVEYED` | A rarity border from uncommon, heavier from rare; the relief tinted in the rarity hue from epic; a round certified stamp at legendary |

Form follows the run. [RunForm](../../app/Services/Run/Story/Card/RunForm.php) resolves to race
(Strava `workout_type` 1), then PR, then long, then no-GPS, then easy. A race heads every style
with its name and makes the finish time the hero, so the stat row spends its time cell on distance.
Where the rarity word sits beside the route (the broadsheet's field, the ticket's feed card), the
route box starts below the word by the end ring's reach, so a route ending in that corner never
touches it. A one-liner under a rarity word (the broadsheet, the topo plate) likewise starts a
fixed clearance below it. The route placeholder is keyed on the polyline rather than the form, so any route-less run gets its
style's placeholder whatever its form. Weather, when its chip is on, rides in each style's foot
beside the place. No style prints a race's splits.

Two aspects: `story` at 1080x1920 and `feed` at 1080x1080. A story card holds its content inside
`SAFE_TOP`..`SAFE_BOTTOM` ([types.ts](../../resources/js/lib/card/types.ts)), and the band above
and below is the card's own ground — a deliberate mat rather than dead space, so a story app's
chrome covers nothing.

## Stickers

A sticker is the run's numbers or shape with nothing behind them, to paste onto the athlete's own
photo or video in a story editor, in the genre of Strava's stats overlay. Five ship
([stickers.ts](../../resources/js/lib/card/styles/stickers.ts), `STICKER_STYLES` in
[types.ts](../../resources/js/lib/card/types.ts)):

| Sticker | Draws |
|---|---|
| Stats column | Distance, pace and time stacked, a mono label over each Fraunces figure, the lockup under them |
| Route + stats | The route line, the same three facts in a row under it, the lockup |
| Big figure | The distance as one huge Fraunces figure over a mono caption (kind and time) led by the mark |
| Trace + mark | The route line alone, the mark small at its foot |
| One-liner | The run's one-liner alone as the cards' Fraunces voice line beside the small mark, wrapped as a block to a 560-unit measure at 64 units, stepped down only when it needs more than six rows |

Every glyph is in one ink, white or black (`STICKER_INK_HEX` in
[palette.ts](../../resources/js/lib/card/palette.ts)), and the mark's outer arc stays horizon.
There is no plate, border, chip or shadow, so the ink is the only legibility control: white holds
on dark photos and black on bright ones. No sticker follows the fact chips, so
`printsFact` is false for each of them and the popup shows no chips in sticker mode. The one-liner
is its own sticker instead, so the athlete can place it apart from the numbers, and picking it is
the opt-in: it prints the one-liner whatever the card chip says. The picker hides a sticker
the run cannot fill rather than disabling it (`printTargets` in
[print.ts](../../resources/js/lib/card/print.ts)): a run with no drawable route gets neither
route-led sticker, and a run with no one-liner yet gets no one-liner sticker.

A sticker has no aspect. `renderPrint` draws it at twice its square box, finds the box round every
pixel with any alpha (`contentBox`), and scales that box so the file's long side is 1080px with a
clear 24px margin (`stickerCrop`), so every corner pixel is transparent and a pasted sticker stays
sharp when resized. Copy, download and the share sheet all hand out that same PNG, alpha intact.

The exported image is fixed-palette: every value in
[palette.ts](../../resources/js/lib/card/palette.ts) is the literal light-ground token, because a
shared image has no ground to follow. Only the popup's own chrome is ground-reactive.

## The popup

[ShareCardModal](../../resources/js/components/card/ShareCardModal.tsx) is a bottom sheet at phone
width and a centred 480px dialog from 900px up, on the shared
[Overlay](../../resources/js/components/ui/Overlay.tsx), so Back closes it. It draws no grip, since
only a real drag-to-dismiss sheet may. A card/sticker switch sits in the header. Under it is one
large preview, swipeable and walkable with the arrow keys, then a thumbnail picker with one
thumbnail per style of the chosen kind. Under the picker, cards get the story/feed choice and
stickers the white/black ink; both are the shared
[ToggleGroup](../../resources/js/components/ui/toggle-group.tsx). Icon chips toggle the
optional facts, and a chip is hidden rather than disabled both for a fact the run lacks and for
one the chosen print leaves off (`printsFact` in
[print.ts](../../resources/js/lib/card/print.ts)): badges on the broadsheet's feed card, heart
rate, elevation and badges on the topo plate's, and every chip on a sticker. An action bar is
pinned to the sheet's foot: copy image leads, with share (the PNG as a file, falling back to the
run's URL) and download as icon buttons beside it.

A sticker previews over a checkerboard, dark under white ink and light under black. The popup
draws it behind the transparent print, so it never reaches the file.

In story mode a faint scrim marks the bands a story app's own UI covers. It is drawn over the
print by the popup and never by the renderer, so it cannot reach the exported file.

[useCardPrints](../../resources/js/components/card/useCardPrints.ts) draws the style on screen
first and the other thumbnails after, and memoises every result by `{kind, style, aspect or ink,
facts}`, counting only the facts that print shows (`printKey`), so a chip flip never redraws a
sticker. Switching
back to a tuple already drawn is a map lookup, so no progress is shown for it at all; a genuinely
new one keeps the previous print on screen under a bar, and only a first draw with nothing to show
gets a skeleton. A draw that fails offers a retry.

Distance, time, pace, the route or its placeholder, the date, the place and the lockup are on
every card and have no switch.

**The one-liner chip** prints the run's speech headline, the same line "What temari says" opens
with on the run page ([NarrationContent::headline()](../../app/Services/AI/Narrators/NarrationContent.php)):
the post-run speech's title, or its first sentence when it has none. It never prints the card
flavor text, which is written about the card (rarity, special move) rather than the run. It sets as a Fraunces voice line above the route, beside a small mark on the ticket and the plate and
alone on the broadsheet's lime, where the mark's outer arc would vanish. `CardFacts` ships it as `flavor`
([RunController](../../app/Http/Controllers/RunController.php) `cardPayload()`), null until the
speech is generated, and the chip is hidden then. It is off by default (`DEFAULT_FACTS`), wraps to the measured width and steps down
in size until it sets in three rows. The share sheet's text caption is the same line
(`quote` in [useRunShow](../../resources/js/pages/Runs/useRunShow.ts)), so the image and its caption agree.

## The lockup

Every card signs off with the Login lockup: the real [TemariMark](../../resources/js/components/TemariMark.tsx)
arcs, shared as `MARK_ARCS` rather than redrawn, then "temari" in JetBrains Mono 700
(`lockup()` in [svg.ts](../../resources/js/lib/card/svg.ts)). The outer arc is always horizon, so
the lockup sits where lime shows: the broadsheet's cream foot, the ticket's ink band, the plate's
foot.

## See also

- [[cards-collection]] — where the card's rarity, badges and special move come from
- [[telegram-notifications]] — the post-run message, which links to the run rather than attaching a print
- [[design-tokens]] — the palette the card's literal hexes mirror
