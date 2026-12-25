---
title: Rebrand Temari from bunny/Daybreak to a thread-ball character
description: Full character replacement (bunny → ball-bodied thread character) and palette rename (Daybreak → Threadwork), tying the visual identity to the training arc; rarity hex and the accessory data model stay unchanged.
tags: [decision, design]
status: superseded
superseded_by: temari-keeps-score-persona
reviewed: 2026-08-11
code_refs:
  - resources/js/components/TemariMark.tsx
  - app/Enums/Rarity.php
  - resources/css/app.css
---

# Rebrand Temari from bunny/Daybreak to a thread-ball character

> **`FaceIcon` is gone too (2026-09-24).** The flat face that replaced this note's art was itself
> replaced by the living brand mark, the logo's arcs posed per mood. See
> [[mascot-is-the-living-brand-mark]]. The decision below is unchanged; only its surfaces are.

> **`shareCard.ts` is gone too (2026-09-18).** `#968` retired the client canvas renderer; the
> share card is now server-rendered only. The decision below is unchanged, only its surfaces are.

> **The art this note describes no longer ships (2026-08-31).** `PP2` of the prototype-parity
> program deleted `TemariProto.tsx`, the ten faces, the eight pose names, thread coverage, the
> per-slot accessory rendering and `BrandMark`'s `TemariGlyph`. The character is now one flat
> line-art face plus the ring brand mark — see [[temari-mascot]]. The decision below stands as the
> record of why the bunny was replaced and why the accessory *data model* was left alone (it still
> is); only the drawing it chose is gone. Rarity's hex ladder and the Threadwork palette are
> unchanged.
>
> **Partially superseded (2026-08-13) by [[temari-keeps-score-persona]].** Only the *persona* stance below is replaced: the "friend who runs alongside you" framing this note cites as the reason the character kept a face and an expression carrier. Temari is now a training partner who keeps score. Everything else here still stands and is the current design: the ball-bodied form, the 8 pose names, thread coverage as the season-phase progress language, the accessory rendering-vs-data-model split, the unchanged rarity hex ladder, and the Threadwork palette.

**Status:** Accepted (documented 2026-08-11, resolved in a full `/grilling` session 2026-08-10/11).

> **Fact update, 2026-09-02 (`W2`).** The decision and its reasoning stand unchanged, but the
> character it describes is gone: `PP2` replaced the ball-bodied mascot with the prototype's
> **Further superseded (2026-09-09) on one fact only.** The paragraph below says the accessory
> *catalog* and its unlock rows survive. They do not: the whole unlock system — the 25-key catalog,
> `user_unlocks`, both grant actions and the `unlock` notification kind — was removed once nothing
> read a grant (see [[gamification]]). The rendering-vs-data-model split this note argues for is
> now moot rather than wrong; everything else here still stands.
>
> `FaceIcon` under P10, and `W2` swept what was left behind it — the `EquippedAccessories` service,
> the `equippedAccessories` shared prop, the `user_unlocks.equipped` column, and the brand
> generators that drew the poses and the 25 accessory SVGs. The accessory *catalog* and its unlock
> rows survive; only the wardrobe that wore them is gone.
>
> **Fact update, 2026-09-08.** The "Not done" line below claiming "no dark-mode variant (the app
> stays light-mode only)" is stale: `F2` shipped a dark ground and `data-theme` switch, and the
> default now follows the device. See [[dark-is-the-default-ground]] and
> [[system-is-the-default-ground]].

## Context

Temari shipped its whole life as a bunny character on a "Daybreak" palette (`app.css`'s literal framing: pre-dawn Jakarta at 05:30). Neither had any connection to the app's own domain model. By the time of this decision the app had grown a real training arc — a periodized season with `base`/`build`/`peak`/`taper` phases (Slice 6/7) and a badge/rarity ladder (Slice 4/7) — and the bunny form had no way to express either. The identity was arbitrary where the app now has structure worth showing.

Nothing in the prior codebase or docs referenced the temari (手鞠) etymology — a traditional Japanese hand-wound thread ball, built up thread-by-thread over time, historically gifted between friends. Adopting it here is a new deliberate choice, not a rediscovery: it gives the character a literal, thread-by-thread growth mechanic that maps directly onto the season's progress, which the bunny form never had.

## Decision

- **Full character replacement, not a reskin.** The bunny form (`TemariProto.tsx`, `BrandMark.tsx`'s `BunnyGlyph`, `shareCard.ts`'s `bunnySvg()`/`loadBunny()`) retired in favor of a ball-bodied character with a face (eyes/mouth on the ball's surface) — chosen over a limbed thread-wrapped hybrid or a faceless abstract icon so the "friend who runs alongside you" persona keeps an expression/warmth carrier in narration UI. It moves by bouncing/rolling, not walking. The same 8 pose names carry over unchanged (`proud`/`pumped`/`excited`/`holding`/`reading`/`wobble`/`observational`/`glow`) since narrators and components across the app reference them by name; renaming would have been unrelated churn. `BunnyGlyph`/`bunnySvg`/`loadBunny` ported to `TemariGlyph`/`temariSvg`/`loadTemari`.
- **The training arc gets a real rendering tie-in, scoped to one site.** Thread coverage over the ball's core builds through discrete season-phase states (`base`/`build`/`peak`/`taper`), rendered only in the Plan tab's season summary — not globally, since a phase-aware mascot everywhere would require every call site to track the current phase. Self-scaled deload weeks pause accretion rather than reset it, matching the season's own self-scaling design.
- **Accessory rendering changed, the data model didn't.** The 6-slot enum, 25-item unlock catalog, and `EquippedAccessories`'s schema stayed exactly as Slice 2f/4 left them — no new migration. Only `TemariProto.tsx`'s per-slot SVG rendering changed to fit a limbless ball: `medal` hangs from a loop at the crown, `aura` is an ambient glow ring, `headband` is a ribbon bow at the crown, `shirt`/`shorts` are thread-band wraps around the ball's upper/lower hemisphere, and `shoes` is a trailing ribbon suggesting motion.
- **Rarity's hex ladder stays exactly as-is.** `Rarity::hexColor()` (gray→green→blue→purple→gold, [`hexColor()`](../../app/Enums/Rarity.php)) was never re-hued — re-hueing a proven, widely-used loot-ladder signal (filter chips, dots, section headers) is separate blast radius this decision didn't ask for. Card chrome instead gained an additive thread-band accent whose density scales with tier, layered on the unchanged rarity colors. *(Superseded 2026-10-09: `Rarity::hexColor()` was removed with the server card renderer; `RARITY_HEX` in [runcard.ts](../../resources/js/lib/runcard.ts) is now the ladder's only home.)* *(Superseded 2026-12-25: `RARITY_HEX` was removed with [[share-prints-follow-the-run-page]]; the ladder lives in the `--color-rarity-*` tokens.)*
- **The palette renamed Daybreak → Threadwork** (jewel-tone thread family — crimson/gold/indigo/emerald/violet — on a warm linen canvas, replacing the sky/horizon/cream "pre-dawn Jakarta" framing). Token *identifiers* stayed stable; only hex values and naming/comments changed, so existing Tailwind call sites repainted for free. See [design-tokens.md](../design-tokens.md).
- **The marketing intro video was removed outright**, not just left unreferenced — `docs/marketing/`, `public/videos/intro.mp4`, and its poster image are gone, since they depicted the retired bunny identity and re-shooting was out of scope. The Login page's video hero was replaced with a static render of the new mascot rather than left blank.

## Consequences

- **Enables:** a mascot that visually reflects the app's own training-arc and rarity systems instead of an arbitrary skin; one coherent jewel-tone palette instead of a sky/dawn metaphor unrelated to running or thread; a cheaper story for future accessory art (thread bands compose naturally, a limbed wardrobe didn't).
- **Costs:** every surface that renders the mascot, a brand mark, or a share card needed a coordinated pass in the same window (Slices 9a/9b/9d merged first; 9c's rarity/card-chrome thread-band accent lands after, rebasing onto the ported `shareCard.ts`). The retired intro video's Remotion source was never committed and is not preserved by this change.
- **Not done:** no accessory slot/catalog rename (rendering-only, per the accessory rendering-vs-data-model split above), no rarity re-hue, no dark-mode variant (the app stays light-mode only).

## See also

- [[voice-and-tone]] — the character section describing the thread-ball's visual mechanics for narration/UI writers.
- [[design-tokens]] — the Threadwork token reference.
