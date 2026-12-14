---
title: Temari's face
description: The living brand mark (the logo's two arcs posed per mood), how each surface presents it, and the fixed brand mark itself.
tags: [feature, temari]
status: living
reviewed: 2026-12-14
code_refs:
  - resources/js/components/temari/TemariMascot.tsx
  - resources/js/components/temari/MascotWatermark.tsx
  - resources/js/components/TemariMark.tsx
  - resources/js/components/HeaderBrandMark.tsx
---

# Temari's face

Temari is the app's running companion, the same character that narrates every recap, speech and
insight. It is drawn as the **living brand mark**: the logo's two nested arcs, posed to a mood,
with a small face inside. Why this replaced the one-smile `FaceIcon` is recorded in
[[mascot-is-the-living-brand-mark]]; how it is presented, in [[mascot-watermark-replaces-the-corner-peek]].

**No dedicated route.** Every pose, size, motion and presentation mode is rendered live in the
`/devtools/design` catalogue ([TemariMascot.examples.tsx](../../resources/js/components/temari/TemariMascot.examples.tsx),
[MascotWatermark.examples.tsx](../../resources/js/components/temari/MascotWatermark.examples.tsx)) on
both grounds and on sky.

## System dependencies

- **Design tokens.** Arcs and features resolve to `--color-*` tokens in [[design-tokens]]: the outer arc on `horizon`, the inner on the mood's `-ink` tier (blazing keeps the vivid gold), features on `foreground`.
- **Vibe & mood.** A run `Mood` picks the pose on run surfaces; the daily vibe does on Today and Profile, via `moodForVibe` — except a planned rest day on Today, which always poses `sleepy` regardless of vibe. See [[vibe-and-mood]].
- **AI pipeline.** A card whose narration is `queued`/`processing` switches its mascot to `thinking` (`writingPose`). See [[ai-pipeline]].
- **Voice.** What Temari says follows [[voice-and-tone]].

## TemariMascot

[TemariMascot.tsx](../../resources/js/components/temari/TemariMascot.tsx) holds a `POSES` table:
per pose, the outer and inner arc spans, an optional tilt, the inner colour, and the face (eyes,
brows, mouth). The poses are the six run moods plus `neutral`, `concerned` (worried brows, flat
mouth, for a destructive confirmation), `sleepy` (dotted outer arc) and `thinking` (short
counter-rotating arcs).

| prop | what it does |
|---|---|
| `pose` | which entry of `POSES` to draw |
| `size` | both axes; the face drops to eyes only when it would render under 32px |
| `drawIn` | traces the arcs in once on mount (reuses `.draw-in`); off under reduced motion |
| `faceOnly` | just the face, cropped to fill the box, for a slot another ring already frames |

`writingPose(pose, ...blocks)` returns `thinking` while any block is being written.

## Presentation modes

Every hero, Today and every recap card carries its own **watermark**; smaller placements use a lighter mode.

| mode | what it is | surfaces |
|---|---|---|
| Watermark | [MascotWatermark](../../resources/js/components/temari/MascotWatermark.tsx), 12.5rem (200px at the base type step) and faint, sized in rem so it keeps its place as the root type steps up on wide screens, bleeding off the card's edge behind the content; each surface passes its own placement, where its content leaves the face readable. The card is `relative isolate overflow-hidden` | top-right: RunHero (below the share button), TodaySession (beside the eyebrow, showing through the translucent session box), ProfileHero (the header's open middle from 900px); bottom-right, where the voice text ends: every RecapCard, weekly in the Feed and monthly in the Calendar, and Race's duel card, posed from the goal gap |
| Gutter tag | 40px beside the voice line, above the eyes-only cut so the whole face shows | RunLenses header, NoPlanCard |
| Sleepy inline | the `sleepy` pose beside the copy | EmptyPanel, EmptyRunsState (`thinking` while a sync runs) |
| Hero + draw-in | 72px, traced in once | Onboarding's connected step, TemariNudgeModal (its `pose` prop: `neutral` for the notification and demo nudges, `neutral` for the replan confirms, `concerned` for the destructive confirms: delete account, clear race, reset zones and the disconnects) |
| Face only | the face as the centre of a ring | Onboarding's required-pace ring |
| Thinking mark | 40px `thinking` beside AnalysisStatus's skeleton, opt-in via `thinkingMark` | the calendar's weekly recap |

It is **absent from the Login, Trends and Settings pages**, which must not gain one. The one exception is a confirmation opened *from* Settings (delete account, the disconnects, resetting or resyncing zones, saving training preferences), which draws Temari.

## TemariMark

[TemariMark.tsx](../../resources/js/components/TemariMark.tsx) is the brand mark: two nested open
arcs, the outer always on `--color-horizon`, the inner following a `color` prop. The mascot is
built from its geometry, but the mark itself **never reacts** to mood. It is drawn by
[HeaderBrandMark](../../resources/js/components/HeaderBrandMark.tsx),
[BrandMark](../../resources/js/components/BrandMark.tsx) on Login,
[RouteGlyph](../../resources/js/components/card/RouteGlyph.tsx), and every share-card print, which
signs off with the Login lockup (the mark plus "temari" in JetBrains Mono 700) built from the same
`MARK_ARCS` path data (see [[share-card]]).

## See also

- [[mascot-is-the-living-brand-mark]]: the decision and what was rejected
- [[mascot-watermark-replaces-the-corner-peek]]: why the peek became a watermark
- [[design-tokens]]: the palette these strokes resolve through
- [[voice-and-tone]]: what Temari actually *says*
