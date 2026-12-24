---
title: Temari's face
description: The living brand mark (the logo's two arcs posed per mood), how each surface presents it, and the fixed brand mark itself.
tags: [feature, temari]
status: living
reviewed: 2026-12-23
code_refs:
    - resources/js/components/temari/TemariMascot.tsx
    - resources/js/components/temari/RingGauge.tsx
    - resources/js/components/temari/EffortHero.tsx
    - resources/js/components/TemariMark.tsx
    - resources/js/components/HeaderBrandMark.tsx
---

# Temari's face

Temari is the app's running companion, the same character that narrates every recap, speech and
insight. It is drawn as the **living brand mark**: the logo's two nested arcs, posed to a mood,
with a small face inside. Why this replaced the one-smile `FaceIcon` is recorded in
[[mascot-is-the-living-brand-mark]]; how it is presented, in [[temari-is-the-gauge-not-a-watermark]].

**No dedicated route.** Every pose, size, motion and presentation mode is rendered live in the
`/devtools/design` catalogue ([TemariMascot.examples.tsx](../../resources/js/components/temari/TemariMascot.examples.tsx),
[RingGauge.examples.tsx](../../resources/js/components/temari/RingGauge.examples.tsx)) on
both grounds and on sky.

## System dependencies

- **Design tokens.** Arcs and features resolve to `--color-*` tokens in [[design-tokens]]: the outer arc on `horizon`, the inner on the mood's `-ink` tier (blazing keeps the vivid gold), features on `foreground`.
- **Vibe & mood.** A run `Mood` picks the pose on run surfaces. See [[vibe-and-mood]].
- **AI pipeline.** A card whose narration is `queued`/`processing` switches its mascot to `thinking` (`writingPose`). See [[ai-pipeline]].
- **Voice.** What Temari says follows [[voice-and-tone]].

## TemariMascot

[TemariMascot.tsx](../../resources/js/components/temari/TemariMascot.tsx) holds a `POSES` table:
per pose, the outer and inner arc spans, an optional tilt, the inner colour, and the face (eyes,
brows, mouth). The poses are the six run moods plus `neutral`, `concerned` (worried brows, flat
mouth, for a destructive confirmation), `sleepy` (dotted outer arc) and `thinking` (short
counter-rotating arcs).

| prop       | what it does                                                                   |
| ---------- | ------------------------------------------------------------------------------ |
| `pose`     | which entry of `POSES` to draw                                                 |
| `size`     | both axes; the face drops to eyes only when it would render under 32px         |
| `drawIn`   | traces the arcs in once on mount (reuses `.draw-in`); off under reduced motion |
| `color`    | the ink of the face; `currentColor` takes the block's own text color           |
| `faceOnly` | just the face, cropped to fill the box, for a slot another ring already frames |

`writingPose(pose, ...blocks)` returns `thinking` while any block is being written.

## Presentation modes

Temari is the **gauge** at the centre of a hero; smaller placements use a lighter mode.

| mode           | what it is                                                                                                                                                                                  | surfaces                                                                                                                                                                                                                                                  |
| -------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Gauge          | [RingGauge](../../resources/js/components/temari/RingGauge.tsx): today's distance on the outer ring, the week's on the inner one, the posed face inside. A dotted track has nothing to fill | [EffortHero](../../resources/js/components/temari/EffortHero.tsx) on Home (`thinking` while the first sync runs) and the [[landing]] page's opening                                                                                                       |
| Ringed face    | [FaceRing](../../resources/js/components/temari/FaceRing.tsx): one ring round the face, dotted, whole or split into coloured parts                                                          | Profile's and Race's heroes                                                                                                                                                                                                                               |
| Gutter tag     | 44px beside the voice line, above the eyes-only cut so the whole face shows                                                                                                                 | RunLenses header, the run's effort picker                                                                                                                                                                                                                 |
| Sleepy inline  | the `sleepy` pose beside the copy                                                                                                                                                           | the Inbox's empty card                                                                                                                                                                                                                                    |
| Hero + draw-in | 72px, traced in once                                                                                                                                                                        | Onboarding's connected step, TemariNudgeModal (its `pose` prop: `neutral` for the notification and demo nudges, `neutral` for the replan confirms, `concerned` for the destructive confirms: delete account, clear race, reset zones and the disconnects) |
| Face only      | the face as the centre of a ring                                                                                                                                                            | Onboarding's required-pace ring                                                                                                                                                                                                                           |

It is **absent from the Trends and Settings pages**, which must not gain one. The one exception is a confirmation opened _from_ Settings (delete account, the disconnects, resetting or resyncing zones, leaving with unsaved changes), which draws Temari.

## TemariMark

[TemariMark.tsx](../../resources/js/components/TemariMark.tsx) is the brand mark: two nested open
arcs, the outer on `--color-horizon` and the inner following a `color` prop. The top bar alone
recolors the outer one (`outerColor`), to a single dark mark on the amber and lime blocks. The mascot is
built from its geometry, but the mark itself **never reacts** to mood. It is drawn by
[HeaderBrandMark](../../resources/js/components/HeaderBrandMark.tsx), in the top bar and on the
[[landing]] page, and every share-card print, which
signs off with its own lockup (the mark plus "temari" in JetBrains Mono 700) built from the same
`MARK_ARCS` path data (see [[share-card]]).

## See also

- [[mascot-is-the-living-brand-mark]]: the decision and what was rejected
- [[temari-is-the-gauge-not-a-watermark]]: why the watermark became a gauge
- [[design-tokens]]: the palette these strokes resolve through
- [[voice-and-tone]]: what Temari actually _says_
