---
title: Share card — one browser renderer, four print styles
description: The card a run is shared as, and the transparent stickers beside it. One SVG renderer in the browser, four card styles and six stickers the athlete picks, five run forms, one layout cut to the card, no server round trip.
tags: [feature, cards]
status: living
reviewed: 2026-12-20
code_refs:
  - resources/js/lib/card/print.ts
  - resources/js/lib/card/svg.ts
  - resources/js/lib/card/styles/parts.ts
  - resources/js/lib/card/styles/stickers.ts
  - resources/js/lib/card/styles/splits.ts
  - resources/js/lib/card/splits.ts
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
Everything the file references is inline — including the three font faces, embedded as data URLs,
because an SVG loaded through an `<img>` renders in its own document and cannot see the page's web
fonts. Nothing external means the canvas is never tainted, so `toBlob` works.

The embedded Fraunces italic is the `standard` subset (weight and optical size), the same file the page loads. The `full` subset adds the `SOFT` and `WONK` axes, but no print sets them and every card and sticker export draws the same pixels with either, so prints embed the lighter file. The hero figures and other Fraunces text keep the wonky default.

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

## Styles, forms and the workout label

Four styles ship and the athlete picks; none is suggested as a default.

| Style | Composition | PR | No route | Rarity escalates by |
|---|---|---|---|---|
| Broadsheet | Lime block: a full-bleed brand-lime field over a cream foot, the route in ink on the field, one huge Fraunces-italic figure straddling the fold, a mono stat row under it | Finish time becomes the hero; an ink "new best" stamp on the field | A dashed frame marked "no GPS" | The rarity word from uncommon; the route in the rarity colour between rarity edge bars on the field from epic; a rarity wash over the foot at legendary |
| Ticket | Boarding pass: a high-contrast cream pass cut out on its own, its tear notches see-through, an ink band carrying the lockup and the pass's name, a mono hero, the route in a window, a tear-off foot whose barcode is the run's pace profile, km by km | A citrus "record pass" band | The window cancelled with a hatch and an ink "no route" band | A rarity bar under the band from uncommon, thicker at rare; from epic the band itself in the rarity colour, which replaces the bar (a PR's citrus band keeps it); a rarity border round the whole pass at legendary |
| Topo plate | Relief plate: a cream plate whose map is a lime-tinted hypsometric relief under the route, three big mono figures, a lockup foot | A round "new best" survey stamp | A flat survey grid with no relief, labelled `UNSURVEYED` | A rarity border from uncommon, heavier from rare; the relief tinted in the rarity hue from epic; a round certified stamp at legendary |
| Splits | Skyline on the sky ground: one bar per stretch of a workout, or per km of a race, its height the stretch's speed; each printed pace stands on its bar, flat when it fits and turned up when it doesn't. The fastest bar is lime; warm-up and cool-down are dimmed; recoveries are thin, low and unnumbered | Finish time becomes the hero, the distance moves into the stat row, and a lime "new best" tag sits by the heading | Draws no route, so has no placeholder | Rarity does not escalate it |

Form follows the run. [RunForm](../../app/Services/Run/Story/Card/RunForm.php) resolves to race
(Strava `workout_type` 1), then PR, then long, then no-GPS, then easy. A race heads every style
with its name and makes the finish time the hero, so the stat row spends its time cell on distance.
Where the rarity word sits beside the route (the broadsheet's field), the route box starts below
the word by the end ring's reach, so a route ending in that corner never touches it. The route placeholder is keyed on the polyline rather than the form, so any route-less run gets its
style's placeholder whatever its form. Weather, when its chip is on, rides in each style's foot
beside the place. Only the Splits style prints a race's splits: the race name heads it, and the race's average pace lies across its km bars as a dashed lime line.

**The workout label.** A quality session names itself where the run's kind sits: the heading of
the broadsheet, topo plate and splits card, the ticket's band in place of RUN PASS (its CLASS cell
keeps the short type), and the big-figure sticker's caption. `CardFacts` ships `workout`: intervals
when the laps show reps by the run page's own interval check, or when the day's judged run did an
interval plan; tempo when it did a tempo plan, with the blocks the day's judge measured on it
(`block_minutes` over `blocks_prescribed`, sent only once `block_pace_sec` says they were measured).
The judged run is the one whose stream the judge measured blocks on (`stream_activity_id`), else
the day's longest, so the label and the rep chart name the same run.
The plan names the run only when the judge found it done (`intent_verdict` hit or too hard) or
the run shows reps, in its laps or as blocks the judge measured in its stream, so an easy run on
an interval day, or a day not yet judged, names none. The day's plan counts as the session it
settled into (`EffectiveSession::settledTypeOf`), so an eased workout names none. The browser builds the label (`kindOf()` in
[facts.ts](../../resources/js/lib/card/facts.ts)): `INTERVALS · 7 × 400 m` from the same session
name the splits print, `TEMPO · 20 min` or `TEMPO · 2 × 10 min` from the blocks, and plain
`INTERVALS` or `TEMPO` when the reps differ or nothing was measured. A race keeps its own heading;
a PR on a workout is named by the workout and still stamped a new best.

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
workout label prints after INTERVALS; a rep length within 5% of a round 100 m prints as that figure. `CardFacts` ships `by` on the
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
splits", rather than hiding it the way a route-less sticker is hidden.

One layout, no story/feed choice: every card exports 1080 wide and as tall as the card itself,
with nothing outside its border. The broadsheet and the splits card are full bleed: their content
starts `CARD_TOP` under the top edge, and the foot ends `CARD_FOOT` above the bottom one
([parts.ts](../../resources/js/lib/card/styles/parts.ts)), so the height follows what the card
prints (badges, a long rep list). The ticket and the topo plate cut the export to the pass or the
plate, the plate's border included, and scale it to 1080 wide (`cardDoc()` in
[svg.ts](../../resources/js/lib/card/svg.ts)); the pass's rounded corners and tear notches are
see-through. A test walks every drawn element of every style, form and fact set and fails on
anything past the edge (`offCard()` in [cardLayout.ts](../../resources/js/test/cardLayout.ts)).

## Stickers

A sticker is the run's numbers or shape with nothing behind them, to paste onto the athlete's own
photo or video in a story editor, in the genre of Strava's stats overlay. Six ship
([stickers.ts](../../resources/js/lib/card/styles/stickers.ts), `STICKER_STYLES` in
[types.ts](../../resources/js/lib/card/types.ts)):

| Sticker | Draws |
|---|---|
| Stats column | Distance, pace and time stacked, a mono label over each Fraunces figure, the lockup under them |
| Route + stats | The route line, the same three facts in a row under it, the lockup |
| Big figure | The distance as one huge Fraunces figure over a mono caption (kind and time) led by the mark |
| Trace + mark | The route line alone, the mark small at its foot |
| One-liner | The run's caption alone as a paragraph in Plus Jakarta Sans 600, a cap-height mark before its first word and every row aligned to that word, wrapped as a block to a 900-unit measure at 64 units and justified to both edges but the last row, stepped down only when it needs more than eight rows |
| Splits | A small mono line over the bars with the run's distance and time (`9.65 km · 50:32`), led by the session (`6 × 800 m`, `4 × 4 min`) when every rep is the same length or time; then a bar per printed row with its pace in the Fraunces figure at the bar's end, each marked with a mono `/km`, a rep row labelled by its length (`400 m`, `1.2 km`) or time (`2 min`) instead of its number when the reps differ, a caret on the fastest and a tick for each recovery; a long race's bars are its whole-km chunks, more than ten reps sit in two columns, and more than twenty in three |

Every glyph is in one ink, white or black (`STICKER_INK_HEX` in
[palette.ts](../../resources/js/lib/card/palette.ts)), and the mark's outer arc stays horizon.
There is no plate, border, chip or shadow, so the ink is the only legibility control: white holds
on dark photos and black on bright ones. No sticker follows the fact chips, so
`printsFact` is false for each of them and the popup shows no chips in sticker mode. The one-liner
is its own sticker instead, so the athlete can place it apart from the numbers, and it is the only
print that sets the caption. The picker hides a sticker
the run cannot fill rather than disabling it (`printTargets` in
[print.ts](../../resources/js/lib/card/print.ts)): a run with no drawable route gets neither
route-led sticker, a run with no caption yet gets no one-liner sticker, and a run with no splits
gets no Splits sticker.

`renderPrint` draws a sticker at twice its square box, finds the box round every pixel with any
alpha (`contentBox`), and scales that box to 90% of a 1080px-wide file (`STICKER_SPAN`), inside a
clear 54px margin (`stickerCrop`), so every sticker is as wide as the next, every corner pixel is
transparent, and a tall one grows taller rather than narrower, up to a story's 1920px
(`STICKER_MAX_HEIGHT`): a sliver, such as the trace of an out-and-back on one straight road, stops
there and sits narrower, centred. Copy, download and the share sheet all hand out that same PNG, alpha intact.

The exported image is fixed-palette: every value in
[palette.ts](../../resources/js/lib/card/palette.ts) is the literal light-ground token, because a
shared image has no ground to follow. Only the popup's own chrome is ground-reactive.

## The popup

[ShareCardModal](../../resources/js/components/card/ShareCardModal.tsx) is a bottom sheet at phone
width and a centred 480px dialog from 900px up, on the shared
[Overlay](../../resources/js/components/ui/Overlay.tsx), so Back closes it. It draws no grip, since
only a real drag-to-dismiss sheet may. A card/sticker switch sits in the header. Under it is one
large preview, swipeable and walkable with the arrow keys, then a thumbnail picker with one
thumbnail per style of the chosen kind. Under the picker, stickers get the white/black ink on the
shared [ToggleGroup](../../resources/js/components/ui/toggle-group.tsx); cards have no shape to
choose. Icon chips toggle the
optional facts, and a chip is hidden rather than disabled both for a fact the run lacks and for
one the chosen print leaves off (`printsFact` in
[print.ts](../../resources/js/lib/card/print.ts)): badges on the Splits card, and every chip on
a sticker. An action bar is
pinned to the sheet's foot: copy image leads, with share (the PNG as a file, falling back to the
run's URL) and download as icon buttons beside it.

A sticker previews over a checkerboard, dark under white ink and light under black. The popup
draws it behind the transparent print, so it never reaches the file.

[useCardPrints](../../resources/js/components/card/useCardPrints.ts) draws the style on screen
first and the other thumbnails after, and memoises every result by `{kind, style, ink,
facts}`, counting only the facts that print shows (`printKey`), so a chip flip never redraws a
sticker. Switching
back to a tuple already drawn is a map lookup, so no progress is shown for it at all; a genuinely
new one keeps the previous print on screen under a bar, and only a first draw with nothing to show
gets a skeleton. A draw that fails offers a retry.

Distance, time, pace, the route or its placeholder, the date, the place and the lockup are on
every card and have no switch.

**The caption** is the post-run speech's share caption
([NarrationContent::shareLine()](../../app/Services/AI/Narrators/NarrationContent.php)): one
paragraph of 3–4 sentences, at most 80 words and 6 numbers (an interval session's rep count and rep distance are free), in temari's voice with no pronoun for
the athlete, that says what the run was and quotes only figures the speech's fact check accepts. It
never mentions heart rate, which the cards' HR chip prints.
The run page never shows it. A speech stored before the caption, or a rule-based one, has none, and
the headline stands in for it: the speech's title, or its first sentence when it has none.
`CardFacts` ships it as `flavor` ([RunController](../../app/Http/Controllers/RunController.php)
`cardPayload()`), null until the speech is generated. Only the one-liner sticker prints it; no card
does, and there is no chip for it. The share sheet's text is the same caption (`quote` in
[useRunShow](../../resources/js/pages/Runs/useRunShow.ts)).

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
