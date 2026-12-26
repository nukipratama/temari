---
title: Share card — one browser renderer, four print styles
description: The card a run is shared as, and the transparent stickers beside it. One SVG renderer in the browser, four card styles and six stickers in the run page's colour, ring and type, no server round trip.
tags: [feature, cards]
status: living
reviewed: 2026-12-25
code_refs:
  - resources/js/lib/card/print.ts
  - resources/js/lib/card/facts.ts
  - resources/js/lib/card/palette.ts
  - resources/js/lib/card/svg.ts
  - resources/js/lib/card/styles/parts.ts
  - resources/js/lib/card/styles/stickers.ts
  - resources/js/lib/card/styles/splits.ts
  - resources/js/lib/card/splits.ts
  - resources/js/lib/runRing.ts
  - app/Services/Run/Story/Card/CardFacts.php
  - resources/js/components/card/ShareCardModal.tsx
---

# Share card — one browser renderer, four print styles

A run's card leaves the app as a PNG the browser makes: the print in the share popup, the file the
athlete downloads or copies, and the file the native share sheet hands on are all the same blob.
The server renderer that used to own this retired — it was too slow on first open and
on every switch, and it loaded a four-core box shared with production and CI. There is still
exactly one renderer, and it now runs where the athlete is.

## The renderer

[print.ts](../../resources/js/lib/card/print.ts) composes the chosen style's SVG 1080 wide and
as tall as the card, loads it into an `Image`, draws it onto a canvas and reads a PNG blob back out.
Everything the file references is inline — including the one font face, Plus Jakarta Sans, embedded as
a data URL, because an SVG loaded through an `<img>` renders in its own document and cannot see the
page's web fonts. Nothing external means the canvas is never tainted, so `toBlob` works.

The draw waits on `document.fonts.ready` first: the styles fit their boxes by measuring, and
measuring before the faces load silently measures a fallback.

**Text is measured, not guessed.** [svg.ts](../../resources/js/lib/card/svg.ts) keeps a canvas
context for `measureText`, so `fitSize` steps a figure down to exactly the room it has and `fitRows`
takes a second row before it shrinks a label far. A number is never cut. Figures are tabular, which a
canvas cannot ask for, so `measure` counts each digit at the face's tabular advance
(`DIGIT_ADVANCE`) and measures only the rest.

[CardFacts](../../app/Services/Run/Story/Card/CardFacts.php) stays on the server and is the single
reading of the run: distance at one decimal, elapsed time, pace, each km's pace, place, date and the
run's effort. The effort is the one [RunController](../../app/Http/Controllers/RunController.php)
already resolved for the page's hero. It ships with the run page as `card.facts`, with *every*
optional fact resolved — the chips live in the browser, and dropping a fact the client can already
see would cost a request to get it back.

## Colour

A card's ground is the run's effort colour as the run page's hero paints it, and a race is lime
(`PRINT_TONES` in [palette.ts](../../resources/js/lib/card/palette.ts)). Citrus and lime carry dark
text and a dark ring; the darker grounds carry cream text and a lime ring. Rarity colours nothing. See
[[share-prints-follow-the-run-page]].

The exported image is fixed-palette: every value in `palette.ts` is the literal light-ground token,
because a shared image has no ground to follow. Only the popup's own chrome is ground-reactive.

## Cards

| Card | Composition | No route |
|---|---|---|
| Run | The run page's hero: the ring of kms round the route, the big figure with its facts beside it, one line of what and where | Temari's face in the ring |
| Pass | A boarding pass: a band in the run's colour, the figure, the route in a window, and a tear-off foot with a bar per km. Its notches are see-through | Temari's face in the window |
| Map | The route over contours in the run's colour, the figure and its facts on paper under it | Not offered |
| Splits | A bar per stretch of a workout, or per km of a race, its height the stretch's speed, the fastest in the accent; warm-up and cool-down are faint, recoveries thin and unnumbered | Draws no route |

The run card and the ring sticker draw their ring from [runRing.ts](../../resources/js/lib/runRing.ts),
the same geometry as the page's `RunRing`: one arc per km, a faster km thicker, and one unbroken ring
past 12 km.

Every card is 1080×1350. Only the splits card grows, for the list of a session of more than ten reps.

Every card's corners are rounded and see-through, cut by one mask in `cardDoc()`
([svg.ts](../../resources/js/lib/card/svg.ts)), and the popup rounds nothing itself, so the preview
shows the file's own corners. An app that saves the PNG as a JPEG fills them with a solid colour.

**What the figure is.** [RunForm](../../app/Services/Run/Story/Card/RunForm.php) resolves to race
(Strava `workout_type` 1), then PR, then long, then no-GPS, then easy. A race and a PR lead with the
finish time and the distance moves into the facts; any other run leads with the distance.

**The header's right side** holds one thing: a race's name, else a pill with "new best" or the rarity
from uncommon up, else the date (the pass prints the run's kind there and the date on its foot). A
race that also has a pill shows it lower down: in the bottom line, or beside the splits card's heading.

**The bottom line** is what the run was, then climb and weather, with the place on the right. It takes
a second row when one is too short (`bottomRows` in
[parts.ts](../../resources/js/lib/card/styles/parts.ts)). A run with neither a place nor a route says
"no route".

Two tests walk every drawn element of every style, form, effort and fact set, long values included:
one fails on anything past the edge, the other on any text over another (`offCard()` and `overlaps()`
in [cardLayout.ts](../../resources/js/test/cardLayout.ts)).

**The workout label.** A quality session names itself where the run's kind sits. `CardFacts` ships
`workout`: intervals when the laps show reps by the run page's own interval check, or when the day's
judged run did an interval plan; tempo when it did a tempo plan, with the blocks the day's judge
measured on it (`block_minutes` over `blocks_prescribed`, sent only once `block_pace_sec` says they
were measured). The judged run is the one whose stream the judge measured blocks on
(`stream_activity_id`), else the day's longest, so the label and the rep chart name the same run.
The plan names the run only when the judge found it done (`intent_verdict` hit or too hard) or
the run shows reps, in its laps or as blocks the judge measured in its stream, so an easy run on
an interval day, or a day not yet judged, names none. The day's plan counts as the session it
settled into (`EffectiveSession::settledTypeOf`), so an eased workout names none. The browser builds
the label ([facts.ts](../../resources/js/lib/card/facts.ts)): `intervals · 7 × 400 m` from the same
session name the splits print, `tempo · 20 min` or `tempo · 2 × 10 min` from the blocks, and plain
`intervals` or `tempo` when the reps differ or nothing was measured. A race stays "race day". Without a
workout the server names it "long run", "easy run" when the effort was easy, or "run".

## Splits

The Splits style and its sticker chart what the run was made of, read by
[CardFacts](../../app/Services/Run/Story/Card/CardFacts.php) and shipped as `splits`:

- **Reps** when the laps show them by the run page's own interval check
  ([IntervalDetector](../../app/Services/Run/Metrics/IntervalDetector.php), the read
  [SessionIntent](../../app/Services/Run/Metrics/SessionIntent.php) makes), with the laps before,
  between and after them as warm-up, recoveries and cool-down; a rep split by an extra lap press is one
  rep ([[a-rep-is-a-lap-near-the-fastest-pace]]).
- Otherwise **the blocks the day's judge found in this run's stream**:
  [SessionIntentJudge](../../app/Services/Run/Plan/SessionIntentJudge.php) stores where each one ran
  (`stream_spans`, seconds and metres from the start, with `stream_activity_id`) beside its verdict,
  and the card splits the run around them.
- For a race, **every km** of the stream summary, then the trailing part km as its own short bar.

Any other run ships no splits, and the picker hides both Splits prints.

The session name ("6 × 800 m" or "4 × 4 min") exists when every rep shares a length or a time, and is what the
workout label prints after `intervals`; a rep length within 5% of a round 100 m prints as that figure. `CardFacts` ships `by` on the
reps: `time` when every rep runs within 3 s of a whole or half minute and the lengths are not all within 2% of
a round 100 m, otherwise `distance`, so an ambiguous set reads as distance. Time is read off the laps or stream blocks only,
never the day's planned session, whose interval reps are always prescribed in minutes. A timed rep under 2 minutes
prints in seconds (`45 s`, `90 s`); from 2 minutes up whole minutes print as `4 min` and anything else as `2:30`.
A session with unequal reps drops the count. Bars scale speed honestly, from 0.6×
the fastest bar (the floor) to the fastest; only a full km, or in reps mode a work rep, can be the
fastest, never the part km, the warm-up or the cool-down. Anything that prints numbers merges a race of
more than ten full km into whole-km chunks of `ceil(n / 10)` km, which the card hangs on brackets under
its axis and the sticker draws as its bars; above ten reps the numbers wrap into two columns on the card, and the sticker uses three above twenty. The
maths is [splits.ts](../../resources/js/lib/card/splits.ts). See the decision on the build issue.

A session or race under 3 km, or one with no km splits, ships `splits_unavailable` instead, and the picker greys
the Splits thumbnail out of either kind with "splits are off: under 3 km" or "splits are off: no km
splits", rather than hiding it the way the map card and the route sticker are hidden.

## Stickers

A sticker is the run's numbers or shape with nothing behind them, to paste onto the athlete's own
photo or video in a story editor, in the genre of Strava's stats overlay. Six ship
([stickers.ts](../../resources/js/lib/card/styles/stickers.ts), `STICKER_STYLES` in
[types.ts](../../resources/js/lib/card/types.ts)):

| Sticker | Draws |
|---|---|
| Ring | The run card's ring over the figure and its facts |
| Three numbers | Distance, pace and time stacked, each under its label |
| Big number | The distance as one huge figure, with what the run was and its time beside temari's name |
| Route + place | The route line, then the place over its city; no place, no lines |
| Temari's line | The run's caption as a justified paragraph, stepped down until all of it stands |
| Splits | The session, distance and time over a bar per printed row. Every bar starts flush left with its pace after its end, and a small note follows only where the pace does not say it: warm-up, cool-down, a rep's length or time when reps differ, a race's kms. Recoveries are short thin lines. More than ten reps sit in two columns, more than twenty in three |

Every sticker ends on temari's mark and name. Everything is in one ink, white or black
(`STICKER_INK_HEX` in [palette.ts](../../resources/js/lib/card/palette.ts)), except the ring and the
fastest bar, which are lime. There is no plate, chip or shadow, so the ink is the only legibility
control: white holds on dark photos and black on bright ones. No sticker follows the fact chips, so
`printsFact` is false for each of them and the popup shows no chips in sticker mode. The picker hides a
print the run cannot fill rather than disabling it (`printTargets` in
[print.ts](../../resources/js/lib/card/print.ts)): no drawable route, no map card and no route sticker;
no caption yet, no sticker of temari's line; no splits, no splits print of either kind.

`renderPrint` draws a sticker at twice its square box, finds the box round every pixel with any
alpha (`contentBox`), and scales that box to 90% of a 1080px-wide file (`STICKER_SPAN`), inside a
clear 54px margin (`stickerCrop`), so every sticker is as wide as the next, every corner pixel is
transparent, and a tall one grows taller rather than narrower, up to a story's 1920px
(`STICKER_MAX_HEIGHT`): a sliver, such as the trace of an out-and-back on one straight road, stops
there and sits narrower, centred. Copy, download and the share sheet all hand out that same PNG, alpha intact.

## The popup

[ShareCardModal](../../resources/js/components/card/ShareCardModal.tsx) is a bottom sheet at phone
width and a centred 480px dialog from 900px up, on the shared
[Overlay](../../resources/js/components/ui/Overlay.tsx), so Back closes it. It draws no grip, since
only a real drag-to-dismiss sheet may. Its title is centred, and a full-width card/sticker switch sits
under it, then one
large preview, swipeable and walkable with the arrow keys, then a thumbnail picker with one
thumbnail per style of the chosen kind. Under the picker, stickers get the white/black ink on the
shared [ToggleGroup](../../resources/js/components/ui/toggle-group.tsx), and cards get chips for heart
rate, climb and weather, all on when the sheet opens. A chip is hidden rather than disabled both for a
fact the run lacks and for one the chosen print leaves off (`printsFact` in
[print.ts](../../resources/js/lib/card/print.ts)): climb and weather on the splits card, and every
chip on a sticker. An action bar is
pinned to the sheet's foot: share leads (the PNG as a file, or the run's URL only where the browser cannot share one), with copy
image and download as icon buttons beside it.

A sticker previews over a checkerboard, dark under white ink and light under black. The popup
draws it behind the transparent print, so it never reaches the file.

[useCardPrints](../../resources/js/components/card/useCardPrints.ts) draws the style on screen
first and the other thumbnails after, and memoises every result by `{kind, style, ink,
facts}`, counting only the facts that print shows (`printKey`), so a chip flip never redraws a
sticker. Switching
back to a tuple already drawn is a map lookup, so no progress is shown for it at all; a genuinely
new one keeps the previous print on screen under a bar, and only a first draw with nothing to show
gets a skeleton. A draw that fails offers a retry.

Distance, time, pace and the lockup are on every card and have no switch.

**The caption** is the post-run speech's share caption
([NarrationContent::shareLine()](../../app/Services/AI/Narrators/NarrationContent.php)): one
paragraph of 3–4 sentences, at most 80 words and 6 numbers (an interval session's rep count and rep distance are free), in temari's voice with no pronoun for
the athlete, that says what the run was and quotes only figures the speech's fact check accepts. It
never mentions heart rate, which the cards print themselves.
The run page never shows it. A speech stored before the caption, or a rule-based one, has none, and
the headline stands in for it: the speech's title, or its first sentence when it has none.
`CardFacts` ships it as `flavor` ([RunController](../../app/Http/Controllers/RunController.php)
`cardPayload()`), null until the speech is generated. Only the sticker of temari's line prints it; no card
does, and there is no chip for it. A shared link carries the same caption (`quote` in
[useRunShow](../../resources/js/pages/Runs/useRunShow.ts)).

## The lockup

Every print signs itself with the real [TemariMark](../../resources/js/components/TemariMark.tsx)
arcs, shared as `MARK_ARCS` rather than redrawn, then "temari" in Plus Jakarta Sans 800, both in the
print's own ink (`lockup()` in [svg.ts](../../resources/js/lib/card/svg.ts)): in the header of a card,
under the content of a sticker.

## See also

- [[cards-collection]] — where the card's rarity comes from
- [[telegram-notifications]] — the post-run message, which links to the run rather than attaching a print
- [[design-tokens]] — the palette the card's literal hexes mirror
