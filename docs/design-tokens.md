# Design tokens

Single source of truth for the design system. All values are declared in the
`@theme static` block of [resources/css/app.css](../resources/css/app.css); this file is the
human-readable index. When a token moves, reflect it here. CLAUDE.md and the README point here
instead of re-describing the palette so they do not drift again.

**Composition lives elsewhere.** How screens use these tokens (the colour hero, soft cards, which
face speaks, effort colors on run rows) is owned by
[design-system/temari/MASTER.md](../design-system/temari/MASTER.md). This page owns the values and the mechanics behind them.

**What owns what.** `app.css` owns the emitted values — the radius, spacing, elevation and type
scales are declared there directly and nowhere else.
[resources/brand/build-tokens.mjs](../resources/brand/build-tokens.mjs) owns the _colour
derivation rules_: the raw palette, the fill/text split, the outline rule, and the `-ink` tiers
computed per ground so a label clears contrast on whatever it lands on. Change a derived colour's
rule there; change a scale value in `app.css`. The two are held together by
`DesignTokenContrastTest`, which scores the shipped stylesheet against the derivation, and by
`build-tokens-dark.test.ts`, which pins the dark-ground maps.

That script no longer has a second job. It used to emit a `tokens.css` preview alongside a
duplicate copy of the four scales, neither of which anything read; the copies had drifted to a
pre-Pewter palette and were the kind of unpinned duplicate `DesignTokenMirrorsTest` exists to
prevent.

> The palette carried the codename **Threadwork** through v1, borrowed from an
> embroidery metaphor the product no longer tells. The name is retired: this is
> just the design system now. (Unrelated: the AI layer's _mood vocabulary_ —
> `blazing`, `easy`, `gassed` … — is a separate list, documented in
> [[voice-and-tone]].)

Tailwind v4 auto-generates utilities from each `--color-*` / `--text-*` / `--radius-*` /
`--shadow-*` / `--spacing-*` token (e.g. `--color-horizon` → `bg-horizon`, `--shadow-e1` →
`shadow-e1`). The block is declared `@theme static`, so every token is emitted to `:root`
whether or not a utility references it — the tokens tab of `/devtools/design` reads them back out
of the live stylesheet, and a pruned variable would read there as a missing token.

**Two guards enforce this page.** [scripts/check-raw-palette.mjs](../scripts/check-raw-palette.mjs)
(`npm run check:palette`) fails CI on a value that never reached a token — a raw Tailwind
shade, a default `shadow-lg`, a bare `rounded`, a sub-11px rem font size outside the card art. The tokens
tab of `/devtools/design` ([TokenSheet.tsx](../resources/js/components/catalogue/TokenSheet.tsx))
catches the other half: values that _are_ tokenised but inconsistent, by rendering the audits
against the live CSS. It draws Pewter's families only; Tailwind's default palette, which the
vendored Pulse view pulls into the build, is left out.

## Fonts

Three families, one job each:

| Token        | Family            | Use                                                                                                                                                                                                    |
| ------------ | ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `font-serif` | Fraunces (italic) | Page titles and Temari's voice lines (a one-liner or verdict headline, two lines at most). Multi-sentence narrator prose is sans. Renamed from `font-display` to match the prototype's own token name. |
| `font-sans`  | Plus Jakarta Sans | Everything read, **numbers included** (the **default** family). Numbers carry `tabular-nums`                                                                                                           |
| `font-mono`  | JetBrains Mono    | Code in the catalogue, the "temari" wordmark, the share-card prints and the operator's Pulse cards                                                                                                     |

There used to be a fourth, Oswald, scoped to the collectible Card. It was the single biggest
reason the collection read as a different product from the rest of the app, so it is retired
and the card chrome uses the same families, the server-rendered [[share-card]] included.

`font-sans` is Tailwind's default family, so numbers and prose resolve to Plus Jakarta Sans
without a class. Its `tabular-nums` figures share one advance at every weight the app uses, so keep
that utility on any number that changes or lines up in a column. Rule of thumb: **sans = everything
read · serif italic = Temari's lines and page titles · mono = code**. Why numbers left mono:
[[numbers-are-set-in-plus-jakarta-sans]].

**Exemption — the card art layer.** The share card is art, not UI chrome: its type is composed
into the print rather than tokenised. The exemption has one shape — the print styles in
[resources/js/lib/card/styles/](../resources/js/lib/card/styles/)
set every label in mono and the big figures in mono or Fraunces italic; the lockup's wordmark is
mono. No sans is drawn on a card at all; the one sans on any print is the one-liner sticker's
caption paragraph, in Plus Jakarta Sans 600.
Only the operator's Pulse cards set numbers in mono besides.

All three are **self-hosted**: [fonts.css](../resources/css/fonts.css) declares the faces and
Vite fingerprints the `.woff2` into `/build/assets`, which
[Caddyfile](../docker/Caddyfile) serves immutable for a year. It ships the latin subset only
(the app is English-only) as variable fonts — one file per family, plus a second for Fraunces
italic, since Plus Jakarta Sans and JetBrains Mono are only ever used upright. The files come
from the pinned `@fontsource-variable/*` packages rather than being committed as binaries.

**The faces ship whole, and that is a decision, not an oversight.** Fraunces italic is 81.5 kB —
the largest single asset on Home, where it sets exactly one line of text — and a first paint there
pulls 149.3 kB of font in total. Three ways to cut that were measured against the built output:

| what                                                                                        | italic  | upright | visible change                                                                                   |
| ------------------------------------------------------------------------------------------- | ------- | ------- | ------------------------------------------------------------------------------------------------ |
| ship as-is                                                                                  | 81.5 kB | 67.3 kB | —                                                                                                |
| glyph-subset to the latin range fonts.css declares                                          | 80.8 kB | —       | none, and no saving: the fontsource latin subset is already that tight                           |
| drop the `opsz` axis (fontsource's `wght`-only file)                                        | 45.7 kB | 36.6 kB | **yes** — every headline would render Fraunces' 14pt design, and the app sets it from 17 to 52px |
| instance the axes to the _declared_ type scale (`wght` 400–800, `opsz` 12–96)               | 75.8 kB | 62.6 kB | none                                                                                             |
| instance the axes to the sizes actually rendered today (`opsz` 16–56 italic, 14–32 upright) | 65.9 kB | 49.4 kB | none today; a headline at a larger token would silently lose optical sizing                      |

Only the last two are honest options, and the safe one saves ~7%: 11.2 kB across two faces, 5.7 kB
of it on Home's critical path. That does not pay for a font-subsetting build step, a wasm
dependency and a generated asset that can drift from the pinned package — and the 20–27% version
buys its extra bytes by making the type scale unsafe to extend. So the faces stay whole. If font
bytes ever become the binding constraint, the tight instancing is the lever, and it needs a guard
that fails the build when a `font-serif` element renders outside the instanced `opsz` range.

`font-display: swap` on every face means none of this blocks first paint: the headline renders in
Georgia and swaps when Fraunces lands. Sizes and weights in use were measured across 11 routes at
four viewport widths — italic `wght` 400–600 at 17–52px, upright `wght` 400–700 at 16–28px.

This replaced a Google Fonts `<link>`, which put a third-party origin in the critical path of a
cold standalone launch — after the splash had already shown, on a connection the app has no say
over. The error pages ([errors/layout.blade.php](../resources/views/errors/layout.blade.php))
still load from Google, deliberately: they carry their own inlined palette so they can render
when the app, and therefore the Vite manifest, cannot.

## Type scale

**Six text styles.** New UI picks one of these; some components still carry the older roles
below.

| Class          | Face and size             | Use                                  |
| -------------- | ------------------------- | ------------------------------------ |
| `.type-hero`   | sans 800, 72–96px         | The one figure in a hero             |
| `.type-figure` | sans 800, 32px            | The lead number of a card or section |
| `.type-title`  | sans 800, 22px            | A section or card title              |
| `.type-voice`  | Fraunces italic 600, 23px | Temari's line                        |
| `.type-body`   | sans 500, 15px            | Body copy and facts                  |
| `.type-label`  | sans 600, 13px            | Labels, captions, tab names          |

The older scale:

Fluid `clamp()` tokens; each bundles line-height + letter-spacing, so one
utility class lands the full spec.

- **Display** (`text-display-xs` … `text-display-2xl`) — editorial / hero headlines.
- **Headline** (`text-headline-xs` … `text-headline-lg`) — section-level headings.
- **Quote** (`text-quote-md` / `-lg`) — fixed px; body reading should not scale with viewport.
- **Stat** (`text-stat`, 32px) — the big tabular number on KPI / PR cards. A stat tile's number takes
  `text-stat-tile` (30px, from tablet up) and, on a phone, `text-stat-tile-fit`: `min(1.5rem, 28cqi)`,
  so it is at most 24px and a six-character number always fits its tile (the tile is a size container).

The display tier is tuned for **Fraunces**, with `font-optical-sizing: auto` handling the `opsz`
axis per size. Role → class mapping is encoded in the role utilities below (`.text-prose`,
`.narration`, `.narration-dense`, `.text-stat`, `.text-meta`) so call sites name a role instead
of hardcoding.

## Colors

### Fill vs text — the split every saturated family carries

No saturated colour can be both a fill and a label on cream and still pass contrast. So each
family ships as a **pair**: the vivid value is the **fill** (dots, frames, strokes, tinted
cells), and a derived `-ink` value — the same hue darkened until it clears **4.5:1 on paper** —
is the only member allowed to carry **text or an icon**. `text-rarity-legendary` is therefore
always wrong; it is `text-rarity-legendary-ink`. This is the single most common way the palette
gets misused, and it is what the audit on `/devtools/design` exists to catch.

**Paper is not one colour, and the list of them is never written down.** Every derived value
targets the **darkest** ground the app can render, and every audit scores a paper pair against
all of them and reports its **worst**. What counts as "all of them" is _derived_, by
[grounds.mjs](../resources/brand/grounds.mjs): token values come out of the shipped `@theme`
block and its `[data-theme]` overrides ([app.css](../resources/css/app.css):404), and the
set of backgrounds in play comes out of every `bg-*` utility `resources/js` actually paints.
The `body[data-time-of-day]` rules this once also read are gone — dawn-shift was cut and the
reader removed.
[grounds.json](../resources/brand/grounds.json) records only what _kind_ each background is, and
one it does not classify **fails the build** rather than being skipped.

An `-ink` token is scored on three things: every `paper` ground, its own `-bg` cell when it
paints one, and its heaviest `bg-<family>/<alpha>` tint composited over the darkest paper — a
chip prints on the tint, not on the paper under it. All three audits read that same registry:
the generator's colour derivation ([build-tokens.mjs](../resources/brand/build-tokens.mjs):1), the client-side one
behind `/devtools/design` ([designTokens.ts](../resources/js/lib/designTokens.ts):377), and the CI
guard ([DesignTokenContrastTest.php](../tests/Unit/Architecture/DesignTokenContrastTest.php)).

Hand-listing the grounds instead is what shipped the whole hue-derived ink tier at ~4.3:1 on
`cream-deep` — the ground `AppShell` paints under the entire app — while all three audits
reported a pass. See [[ink-grounds-derived-not-listed]].

**The outline rule.** Two fills (legendary gold, uncommon green) cannot reach even 3:1 on paper
without losing the vibrancy that makes a legendary pull feel legendary. WCAG 1.4.11 is satisfied
by an object's _edge_, so those keep their fill and are drawn with a **2px `-ink` outline** — the
edge carries the contrast. Never darken them instead.

| Family  | Tokens                                                                                                    | Role                                                                                                                                                                                                                                                                                                                         |
| ------- | --------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Sky     | `sky` (`#171f28`), `sky-deep` (`#0b1017`), `sky-2` (`#26303d`)                                            | Structure, dark hero panels — and the dark ground itself (`background`/`card`/`popover` map to this family under `[data-theme="dark"]`; see below). Pewter: cold near-black.                                                                                                                                                 |
| Horizon | `horizon` (`#ade047`), `horizon-deep`, `horizon-ink`                                                      | Primary CTA, "earned" / PR state, Temari accent. Pewter: lime. `horizon-ink` for the lime **as text**; `horizon-deep` is a _fill_ and is never text.                                                                                                                                                                         |
| Cream   | `cream` (`#f1f5f8`), `cream-deep`                                                                         | Paper / secondary surface, on-dark text. Pewter: cold near-white.                                                                                                                                                                                                                                                            |
| Ink     | `ink` / `ink-2` / `ink-3` (+ `ink-on-sky`, `ink-on-rarity`)                                               | 3-tier text contrast (primary / supporting / meta); `ink-on-sky` = muted label on a dark sky panel, `ink-on-rarity` = label on a vivid rarity fill                                                                                                                                                                           |
| Surface | `surface`, `surface-card`, `surface-elev`, `surface-warm`, `surface-sunken`                               | App surfaces; `surface-card` = the one linen every card shares; `surface-elev` = floating UI only                                                                                                                                                                                                                            |
| Line    | `line`, `line-strong`                                                                                     | Borders. `line` is the default hairline; `line-strong` is the dashed placeholder edge                                                                                                                                                                                                                                        |
| Mood    | `mood-{blazing,easy,wobbly,gassed,overloaded,chill}` (+ `-bg`, `-ink`)                                    | Calendar cells, mood badges. `-bg` is the pastel cell tint, `-ink` the label                                                                                                                                                                                                                                                 |
| Rarity  | `rarity-{common,uncommon,rare,epic,legendary}` (+ `-ink`)                                                 | Card rarity. Loud on purpose: it is the collectible signal                                                                                                                                                                                                                                                                   |
| Hues    | `leaf` / `leaf-deep` / `leaf-ink`, `ember` / `ember-deep` / `ember-ink`, `citrus` / `citrus-ink`, `stone` | Semantic accents, and the effort scale on run rows and plan tiles (easy `leaf`, steady `citrus`, hard `ember`; mapping in MASTER.md). `citrus` otherwise marks PR / legendary celebration. `-ink` carries the label, `-deep` fills a dark CTA under `text-cream` and is never text. `citrus` has no `-deep`: it fills no CTA |

Every Strava/Telegram connect and reconnect button uses the standard pill
(`pillButtonVariants` in [variants.ts](../resources/js/lib/variants.ts)) with the vendor logo kept
as the icon, per MASTER.md's Buttons component spec. The dedicated `strava-orange` /
`strava-orange-hover` tokens retired once the login screen and every remaining connect/reconnect
site moved off them.

Chart.js and inline SVG cannot read CSS custom properties off a canvas, so a small
hex bridge mirrors the tokens in [chartTokens.ts](../resources/js/lib/chartTokens.ts). Import
from there rather than pasting a hex; it is asserted against `app.css` by its own test. Bold
graphic fills/accents (`PALETTE`) are single-valued and read fine on either ground unchanged; grid
lines, axis/legend labels, a muted secondary-series stroke, and the ink-safe primary line several
trend panels use are text-weight and genuinely flip — those live in `CHART_GROUND`'s `light`/`dark`
pair instead, read live per chart via `useIsChartDark()`.

### Ground-reactive semantic layer (two grounds)

The families above are the app's fixed-identity palette — the same value on every ground. A
second layer sits above them: values that **flip** under `[data-theme="dark"]`, declared as
literal hex both times (never `var()` or `color-mix()` — the guard in
[DesignTokenContrastTest.php](../tests/Unit/Architecture/DesignTokenContrastTest.php) that scores
them parses `#rrggbb` by regex, so either one would silently score nothing). **The default ground
follows the device** ([[system-is-the-default-ground]]); an explicit light or dark is reached via
Settings.

| Token                                            | Light                                       | Dark                                                   | Role                                                                                                                       |
| ------------------------------------------------ | ------------------------------------------- | ------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------- |
| `background` / `foreground`                      | `#e9eff4`, a step darker than cream / ink   | sky-deep / cream                                       | Page ground and its text                                                                                                   |
| `card` / `card-foreground`                       | `#f8fbfe`, a step lighter than cream / ink  | sky / cream                                            | The default card                                                                                                           |
| `popover` / `popover-foreground`                 | surface-elev / ink                          | sky-2 / cream                                          | Floating UI                                                                                                                |
| `primary` / `primary-foreground`                 | horizon / ink                               | horizon / ink                                          | The app's CTA identity, unchanged across grounds                                                                           |
| `secondary`, `muted`, `accent` (+ `-foreground`) | surface-sunken / ink or ink-3               | sky-2 / cream or ink-on-sky                            | Secondary surfaces and de-emphasised text                                                                                  |
| `destructive`                                    | ember                                       | ember                                                  | Constant — not brand, held across grounds like the mood/rarity fills                                                       |
| `border` / `input`                               | line                                        | one step lighter than sky-2                            | Separators, form-control borders                                                                                           |
| `ring`                                           | leaf                                        | leaf                                                   | Focus ring — matches `.focus-ring` below on both grounds                                                                   |
| `icon-accent`                                    | horizon-ink                                 | horizon                                                | Icon tint; the fill/`-ink` split inverts the same way the accent hues do                                                   |
| `text-2` / `text-3`                              | = `ink-2` / `ink-3`                         | derived, lighter than `muted-foreground` / equal to it | A secondary/tertiary text pair distinct from `ink-2`/`ink-3`                                                               |
| `border-strong`                                  | line                                        | one step lighter than sky-2                            | A stronger separator (e.g. the date picker's edge)                                                                         |
| `today-accent`                                   | horizon-ink at 30% over the card            | transparent                                            | The Today card's accent edge — no added edge needed on dark                                                                |
| `stat-ground`                                    | surface-sunken                              | sky                                                    | The gut-check tile (`EffortScore`): the stat-tile ground on light, the sky panel on dark. Equals `secondary` on light only |
| `btn-primary-bg` / `btn-primary-fg`              | horizon-ink / white                         | horizon / ink                                          | Settings' solid "primary" pill                                                                                             |
| `mood-*-bg` / `mood-*-ink`                       | pastel cell / darkened label                | fill at 15% over sky-deep / lightened label            | The six mood cells and their labels, derived as a pair                                                                     |
| `chart-1`..`chart-5`                             | horizon-ink, sky-2, leaf, ember, citrus-ink | same                                                   | Unused by Chart.js (see above); reserved for any future SVG/shadcn chart primitive                                         |

**The `-ink` tier inverts on dark**, for `leaf-ink` / `ember-ink` / `citrus-ink` and the ten
`rarity-*-ink` tokens: on paper the vivid fill is unreadable as text, so it is darkened; on Sky the
opposite holds, so the dark value is the vivid fill itself where that already clears 4.5:1
(`citrus-ink`, `rarity-uncommon-ink`, `rarity-legendary-ink`), or lightened toward white where it
does not (`leaf-ink`, `ember-ink`, `rarity-common/rare/epic-ink`) — derived via `inkOnDark()` in
[build-tokens.mjs](../resources/brand/build-tokens.mjs), worst-cased across sky-deep/sky/sky-2.
`ember-ink` and `leaf-ink` are also worst-cased against their own `bg-<family>/<alpha>` tint over each
of those surfaces, because a status chip and a diff highlight print them on it; `leaf-ink` targets
4.6:1 there for a rendered margin, which moved its dark value from `#57a581` to `#77b699` (owner
decision, 2026-10-03).
`horizon-ink` was originally left out, on the reasoning that the app reaches for `icon-accent` on
dark instead; 33 `text-horizon-ink` call sites rendering `#546d23` on `#0b1017` at 2.9:1 disproved
that, and its dark value is now the vivid `#ade047`.

**The mood cell inverts with its label.** `mood-*-bg` is the vivid fill barely tinted into the
ground — `#d7ecdf` is `mood-easy` at ~15% over cream — so on Sky it is that same fill at 15% over
`sky-deep`, via `tintOnDark()`. Its `mood-*-ink` partner is then derived against that cell as well
as the three Sky surfaces, because the cell is the ground the label most often lands on. Leaving the
pastel behind is what once put a pale-green pill on near-black.

**Season-phase identity colours** live in TypeScript, not in the token layer. The
prototype's `PHASE_COLOR` literals were promoted into four CSS colour tokens, but the periodization display went
on reading [`PHASE_COLORS`](../resources/js/lib/chartTokens.ts) — a different set, with a fifth
`deload` key those tokens never had. The unread four were deleted rather than leave two disagreeing
sources, and the removal is pinned in `DesignTokenDocsTest`'s forbidden list so the name cannot come
back quietly. The set that ships is validated colorblind-safe (CVD ΔE of at least 15 on every
co-occurring pair) via the `dataviz` skill's palette checker — one adjacent pair sits at the
CVD-separation floor, so any phase indicator needs a direct label or texture alongside the colour,
never hue alone.

### Text contrast tiers

Components write the ground-reactive semantic classes below rather than the raw
`text-ink`/`text-ink-2`/`text-ink-3` utilities (those still exist — the raw palette survives
beneath the semantic layer — but they're fixed to the light-mode value and no
longer the call-site vocabulary):

- `text-foreground` — primary text (body, headings, button labels, KPI values). Ground-reactive:
  `--color-ink` on the light ground, `--color-cream` on dark.
- `text-text-2` — supporting body (subtitles, descriptive lines).
- `text-text-3` — labels / timestamps / footnotes / metadata only; never body prose.
- `text-ink-on-sky` — muted metadata label on dark sky panels. Unchanged (already
  ground-scoped by name, no semantic-layer equivalent needed).
- `text-ink-on-rarity` — label printed on a vivid rarity fill (the rarity flag). Unchanged.

All five clear WCAG AA on their intended background.

### CTA contrast

- `horizon` (lime) → **`text-sky`**, never white and never `text-foreground`. This is the one CTA
  where the ground-reactive layer is wrong: `foreground` flips to cream on the dark ground, which is
  the unreadable pairing on lime. The fixed value clears 11.5:1 on both grounds.
- `sky`, the default tone, is ground-reactive: `bg-foreground` under `text-background`, a near-black pill on the light ground and a cream one on the dark ground, so it keeps its shape on every dark surface (12:1 or more against `popover`/`muted`, where the fixed `bg-sky` fill measured 1.25:1).
- `ghost` and `outline` carry no fill; their label is `text-foreground` / `text-text-2`.

## Spacing

A 4px base scale (`--spacing-1` … `--spacing-16`, i.e. `p-4` = 16px), plus **named padding
roles** so a component asks for its _kind_ of padding instead of picking a number. Before the
roles existed there were 23 distinct padding values across the brand previews.

| Role          | Value            | Utility      | Use                                    |
| ------------- | ---------------- | ------------ | -------------------------------------- |
| `--pad-chip`  | `4px 12px`       | `.pad-chip`  | Chips, pills, small badges             |
| `--pad-panel` | `12px 16px`      | `.pad-panel` | Dense panels, list rows, compact cards |
| `--pad-card`  | `16px`           | `.pad-card`  | The default card                       |
| `--pad-hero`  | `24px`           | `.pad-hero`  | Hero cards, big sections               |
| `--pad-page`  | `48px 40px 80px` | `.pad-page`  | Page gutter                            |

Padding is not a Tailwind theme namespace, so the roles ship as `.pad-*` classes in the
`@layer components` block of `app.css`. They sit in the components layer, so a call-site `p-*`
utility still wins when a one-off is genuinely needed.

Section rhythm (unchanged): major section → next major `mt-10`; subsection → next `mt-6`;
`<h2>` → content `mt-3`; page header → first section `mt-8`.

## Radius

| Token           | Value    | Use                                                                                                                                                                                                                                                                                                                   |
| --------------- | -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `rounded-xs`    | 6px      | Bars, progress fills, tiny inner tiles                                                                                                                                                                                                                                                                                |
| `rounded-sm`    | 10px     | Inputs, small tiles, swatches                                                                                                                                                                                                                                                                                         |
| `rounded-md`    | **14px** | Panels and tiles inside a section                                                                                                                                                                                                                                                                                     |
| `rounded-lg`    | 18px     | Larger panels, modals, sheets                                                                                                                                                                                                                                                                                         |
| `rounded-xl`    | 24px     | Takeover surfaces, bottom sheets                                                                                                                                                                                                                                                                                      |
| `rounded-full`  | 9999px   | Pills, chips, avatars, dots                                                                                                                                                                                                                                                                                           |
| `rounded-2xl`   | 18px     | shadcn/prototype primitives — a separate keyword vocabulary, not a continuation of the ladder above                                                                                                                                                                                                                   |
| `rounded-3xl`   | 22px     | shadcn/prototype primitives                                                                                                                                                                                                                                                                                           |
| `rounded-4xl`   | 26px     | shadcn/prototype primitives — lands on the same corner as `rounded-panel`, independently                                                                                                                                                                                                                              |
| `rounded-panel` | 26px     | **The card corner** ([card.tsx](../resources/js/components/ui/card.tsx)) and the hero-panel corner (`EffortHero`). A separate name on purpose: `--radius-lg`/`--shadow-e*` are reused across ~170 unrelated call sites, so new surfaces opt in by name rather than moving shape on everything that already uses them. |

These replace Tailwind's values for the **named steps** above. They do not cover the whole
namespace: bare `rounded` is not a step and would compile to Tailwind's 0.25rem (4px, under the
6px floor), so `npm run check:palette` rejects it; use `rounded-xs`. `2xl`/`3xl`/`4xl` joined the
scale to back the shadcn/prototype component set; before that they were rejected by the
source guard, which is how one screen ended up with four different card corners without them.
Arbitrary radii (`rounded-[11px]`) are not guarded. By convention they belong to the collectible
card art, which is drawn to its own geometry; the calendar's 3px bar caps are the one exception
outside it.

## Elevation

Four warm-tinted steps. Warm, not neutral: a grey shadow on a cream ground reads dirty.

| Step     | Token       | Surface                         | Use                                                                            |
| -------- | ----------- | ------------------------------- | ------------------------------------------------------------------------------ |
| Resting  | `shadow-e1` | `surface-card` / `surface-warm` | Controls and older panels that sit in the document flow; `Card` itself is flat |
| Floating | `shadow-e2` | `surface-elev`                  | Popovers, dropdowns, toasts, tooltips                                          |
| Sheet    | `shadow-e3` | `surface-elev` / `cream`        | Bottom sheets, large detached panels                                           |
| Modal    | `shadow-e4` | `cream` / `sky-deep`            | Full modals (share card, card mount)                                           |

On the dark ground the elevation scale is redefined as a rim rather than a cast, because a shadow
has nowhere to go on a near-black surface: pure black at 60% over `sky-deep` measures 1.06:1,
against 1.14:1 for the light ground's `e1` at 6% over cream, while a hairline of the foreground
reaches 1.33:1 at 10% and 1.85:1 at 20%. Redefining the token rather than its 40 call sites keeps
`shadow-e1` meaning "resting card" on both grounds; `e4` keeps a deep cast too, since a modal sits
over a scrim with room to darken.

Tailwind's default `shadow-*` scale is not used and is rejected by the source guard.
`surface-elev` is reserved for the floating step — never a resting card (that is `surface-card` /
`surface-warm`). Pair each step with its matching surface rather than mixing tiers.

`Card` ([card.tsx](../resources/js/components/ui/card.tsx)) carries no elevation and no border: it
reads by its fill against the page ground. Do not add `shadow-e1` to one at a call site.

### Fixed overlay and fill tokens

Two more tokens hold one value on both grounds, so they sit outside the ground-reactive layer.

| Token     | Value                | Use                                                                                                                                                                  |
| --------- | -------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `--scrim` | `rgba(0, 0, 0, 0.5)` | Modal backdrop behind the share-card sheet and the Temari nudge dialog, read as `var(--scrim)`: no `bg-*` utility, so it stays outside the literal-hex colour guard  |
| `on-fill` | `#ffffff`            | The switch thumb and the skip link label on `leaf-deep` (6.07:1): a mark on a saturated fill, never on paper. Not for text on `leaf` (4.02:1, under the 4.5:1 guard) |

## Motion

Three tiers, built from CSS keyframes in [app.css](../resources/css/app.css) plus the
`.pressable` primitive below. There is no animation library: `framer-motion` came out entirely
once it was measured, because the shell rendered it — a `MotionConfig` provider, the bottom nav's
tab pop, every `PageContainer` entrance — and so every authenticated page paid ~43 KB gzipped for
animations CSS already expresses. Reduced motion is honoured per primitive rather than by a provider: a
`prefers-reduced-motion` block swaps each movement keyframe for its opacity-only twin, so a
transform drops out while the fade survives — the one cue a reduced-motion user still gets.
Anything animating imperatively — the stat count-ups
([useCountUp.ts](../resources/js/hooks/useCountUp.ts)), the confetti burst — reads the same
preference through [useReducedMotion](../resources/js/hooks/useReducedMotion.ts) and snaps to its
end state.

1. **Global / subtle** — press feedback and route transitions; present everywhere, never opt-in.
   `.pressable` (scale 0.97 + 70% opacity dip, 150ms) is the one convention every tappable and
   [PillButton](../resources/js/components/ui/PillButton.tsx) implement, so a link, a nav item and a
   plain button feel identical under the thumb. The retired shadcn button pressed with a 1px
   translate instead, which is why it did not. The one exception is a control with `aria-haspopup`: it keeps
   `touch-manipulation` and gives up the movement, since the popup it opens is anchored to it.
   A link inside running text takes the opacity dip only (`active:opacity-70`), so its text stays
   selectable and iOS long-press Copy Link keeps working.
   A control that rests below full opacity (the faded future weeks of the plan ribbon) sets its own
   deeper `active:opacity-*`, since its resting opacity utility overrides the shared dip.
   Route transitions carry no tokens at all any more: the swap cross-fades through the
   **View Transitions API** (the browser's own animation, tuned only by a 180ms duration in
   `app.css`), and the progress bar it replaced is gone — see [[installed-app-shell]].
   On a phone, a push into a pushed screen and the pop back out slide instead, in the iOS range:
   320ms on `cubic-bezier(0.32, 0.72, 0, 1)`, the incoming screen travelling the full width while
   the one underneath shifts 30% the other way and dims to `brightness(0.8)` (the `nav-slide-*`
   keyframes in `app.css`).
2. **Data reveal** — a page's first showing of real data, not every render. Stat count-ups
   (`useCountUp`, an ease-out curve with no overshoot — a tallying number should land exactly on
   target), route draw-ins (`.draw-in`, SVG `pathLength` 1 with an animated `stroke-dashoffset`),
   and staggered group reveals (`.reveal` children each carrying their own `--reveal-delay`, fed by
   [`revealDelay`](../resources/js/lib/styles.ts)). A popover, a notice or a
   modal panel that has to leave the way it arrived pairs its entrance class with `data-closing` and
   [useExitTransition](../resources/js/hooks/useExitTransition.ts), which holds the element mounted
   for one exit window and reverses the same keyframe.
3. **Celebratory** — reserved for moments that are actually earned; never layered onto routine
   navigation or data loading. Nothing uses this tier: the overlays it was written for (the card
   reveal, the unlock toast and the accessory takeover) were cut, as was the mascot whose
   fidget keyframes defined it.

## Gradients

There is no gradient-text primitive any more. `GradientText` clipped a `linear-gradient` to a
number at display sizes; no screen the prototype draws uses one, so it was swept. Git history
holds it if the treatment is ever wanted back.

## Component utilities

Reusable atomic classes in the `@layer components` block of [app.css](../resources/css/app.css),
built with `@apply` so they compose with token utilities. Prefer these over re-typing the combo.

| Class                                                                | Expands to                                                                           | Use                                                                                        |
| -------------------------------------------------------------------- | ------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------ |
| `.pad-chip` / `.pad-panel` / `.pad-card` / `.pad-hero` / `.pad-page` | the matching `--pad-*` role                                                          | Named padding (see Spacing)                                                                |
| `.focus-ring`                                                        | `focus-visible:ring-2 ring-leaf ring-offset-2 ring-offset-cream` (+ `outline-none`)  | Keyboard focus on cream surfaces (the app default)                                         |
| `.focus-ring-on-sky`                                                 | same, but `ring-offset-sky`                                                          | Keyboard focus on dark sky panels                                                          |
| `.focus-ring-top-bar`                                                | `focus-visible:outline-2` in `--bar-focus`                                           | Keyboard focus in the top bar: leaf on the page, the block's text color on a colored block |
| `.text-label-micro`                                                  | `font-sans text-[11px] font-bold uppercase tracking-[0.08em] tabular-nums`           | Smallest uppercase data caption (card / stat captions, chips, nav)                         |
| `.text-label-small`                                                  | `font-sans text-[12px] font-bold uppercase tracking-[0.08em] tabular-nums`           | Chip-sized and form-field data captions                                                    |
| `.text-label-hero`                                                   | `font-sans text-[11px] font-bold uppercase tracking-[0.08em] tabular-nums`           | Hero data caption                                                                          |
| `.text-eyebrow-micro`                                                | `font-sans text-[0.75rem] font-semibold normal-case tracking-[0.005em] tabular-nums` | Sentence-case section label, smallest tier (sub-section titles)                            |
| `.text-eyebrow-small`                                                | `font-sans text-[0.875rem] font-bold normal-case tracking-[0.005em] tabular-nums`    | Sentence-case section label (card and section titles)                                      |
| `.text-eyebrow-hero`                                                 | `font-sans text-[0.8125rem] font-bold normal-case tracking-[0.01em] tabular-nums`    | Sentence-case page-hero eyebrow                                                            |
| `.text-prose`                                                        | `font-sans text-quote-md text-text-2`                                                | Narrator / body sentences                                                                  |
| `.text-stat`                                                         | `font-sans text-stat font-bold tabular-nums text-foreground`                         | The big tabular KPI / PR number                                                            |
| `.text-stat-sm`                                                      | `font-sans text-2xl font-bold tabular-nums text-foreground`                          | Smaller stat figure (compact tiles)                                                        |
| `.text-meta`                                                         | `font-sans text-[11px] tracking-[0.01em] tabular-nums text-text-3`                   | Date / timestamp / footnote (non-uppercase metadata)                                       |
| `.narration`                                                         | `font-sans text-[14px] leading-[1.45] text-foreground`                               | Narrator prose — the reading register for LLM and rule-based output                        |
| `.narration-dense`                                                   | `font-sans text-[12px] leading-[1.45] text-foreground`                               | Narrator prose, compact tier (list rows, calendar cells, recap cards)                      |

A section label is [Eyebrow](../resources/js/components/ui/Eyebrow.tsx) over the three
`.text-eyebrow-*` tiers, drawn plain with no trailing line. The split follows meaning, not the code
boundary: a **title** names a section or block and is sans sentence case; a **caption** labels one
figure, control, chip, unit or column and is set in caps (`<Eyebrow kind="caption">`, or the
`.text-label-*` utility directly in a form or table). "Hard min this week" is a title; the eyebrow
above a figure in VitalsCard is a caption. A title is never fainter than `text-text-2`. A label whose content is a date or countdown is a
caption, since the date formatters write lowercase months. The operator screens keep their own sans
[SectionHeading](../resources/js/components/narration/SectionHeading.tsx), which nothing outside
`components/narration/` imports.

**The narration measure cap was tried and withdrawn (2026-09-10).** `.narration` and
`.narration-dense` briefly carried `max-w-[65ch]` so laptop and desktop lines fell inside the 45-75
readable range, with one `max-w-none` opt-out on the truncated run note in
[RunListRow.tsx](../resources/js/components/run/RunListRow.tsx); seen in production the whitespace it
left in the recap and today cards read as a layout fault rather than a reading aid, so narrator prose
fills its container again and the opt-out went with it.

Text floor is **11px** in app chrome — no `text-[9px]` / `text-[10px]`, and no rem literal under
`text-[0.6875rem]`, which renders under 11px on the 16px phone root. Prefer a role utility over a raw
size. `npm run check:palette` enforces the rem floor everywhere outside `resources/js/components/card/`.

**Card-scoped exception:** the collectible **card** (the share-image
renderers) is a deliberate TCG artifact, where a sub-11px nameplate, `km` unit and edition number
are part of the trading-card look, not app chrome. Sub-11px is allowed **only inside the card
art**; everywhere else the 11px floor holds.

## Variant maps (cva)

Component style variants live in [resources/js/lib/variants.ts](../resources/js/lib/variants.ts)
as [class-variance-authority](https://cva.style) definitions: `pillButtonVariants`,
`chipVariants`, `outlineChipVariants` (an inline action pill that is not a choice),
`iconButtonVariants` (bare-icon buttons). The axes of `pillButtonVariants`,
`chipVariants` and `eyebrowVariants` are exported on their own (`pillButtonVariantMap`,
`chipVariantMap`, `eyebrowVariantMap`) so the design catalogue draws its variant matrix from the
same map the component renders. Consume the variants with the `cn()` merge helper:

```tsx
import { pillButtonVariants } from '@/lib/variants';
import { cn } from '@/lib/cn';

className={cn(pillButtonVariants({ tone, size }), className)}
```

**There is one card**, `Card` in [card.tsx](../resources/js/components/ui/card.tsx), and MASTER.md
says where it goes: soft cards sit under a page's colour hero, and nothing nests inside one. It is a
single surface — `bg-card` at `rounded-panel`, with no border and no shadow — in two tones:

| Tone      | What it is                                                                                |
| --------- | ----------------------------------------------------------------------------------------- |
| `default` | The card. Every resting surface in the app.                                               |
| `empty`   | The card standing in for content that is not there yet, on a dashed `border-strong` edge. |

The `sky`, `onSky` and `narration` tones of the retired `cardVariants` had no product caller and
went with it, as did `LegacyCard` and `LinkCard`: a card that is a link or a list item
passes the element as `render` (`<Card render={<Link href="/race" />}>`), the Base UI
`useRender` convention.

Padding names its role (`panel` / `card` / `hero` / `none`, default `card`), never a number. A tone or padding
that "just needs to be a bit different" at one call site is the drift this collapse removed —
override with `className` if a one-off is genuinely required, so it stays visible in review.

**Every chip is `Chip`.** `chipVariants` carries four tones: `neutral`, `horizon`,
and the two status tones `positive` (leaf at 18%) and `warning` (ember at 18%),
matching `horizon`'s 18% tint. Every tinted tone is registered in
[grounds.json](../resources/brand/grounds.json) over `paper`, because a chip can land on any surface,
and `DesignTokenContrastTest` fails if one is narrowed to a single mount. `positive` and `warning`
clear AA on every surface on both grounds; `positive` is lowest on the dark sky-2 surfaces (4.63:1).
A chip whose colour _is_ its meaning (an effort band, a card rarity) keeps that colour through `className` on top of the `Chip` shape. Buttons are `PillButton`
in one of six tones; `danger` (`ember-deep` under cream) is the destructive confirmation, and
`muted` at size `xs` is the one compact action pill (edit race, regenerate, reread all, load older).
A row of two or more secondary numbers is [StatTile](../resources/js/components/ui/StatTile.tsx):
MASTER's `bg-secondary` tile on the `.pad-panel` role, the icon and eyebrow on top and the number big
below at the tile step (`text-stat-tile-fit` / `md:text-stat-tile`, see Type scale).
Tiles in a row whose labels can wrap pass `subgrid`, so they share one label row and their numbers share one top.

**Every "pick one" control is `ToggleGroup`** ([toggle-group.tsx](../resources/js/components/ui/toggle-group.tsx)),
the Base UI group restyled to Pewter: rounded hairline pills on the caption tier, the chosen
one on the `horizon` 18% tint with a `horizon-ink` label, in `sm` (inline filters, 32px) or `md`
(sheets and settings, 44px). Base UI owns the arrow-key roving focus and `aria-pressed`. An item
that navigates passes its link as `render` with `nativeButton={false}`, and the group then takes
no `onValueChange`.

The retired primitives (`LegacyCard`, `LinkCard`, `cardVariants`, the shadcn `button` and
`toggle`, `toggleButtonVariants`, `SectionLabel`) cannot come back: `no-restricted-imports` in
[eslint.config.js](../eslint.config.js) fails `npm run lint` with the replacement to use.

Data maps that are _not_ style-variant matrices — [lib/mood.ts](../resources/js/lib/mood.ts) (mood →
label) and [lib/tones.ts](../resources/js/lib/tones.ts) (icon-tile tones) — stay as
plain `Record` lookups; do **not** fold those into cva.

## Common pitfalls

- **Using a fill colour as a label.** `text-mood-blazing` / `text-rarity-legendary` / `text-horizon-deep` / `text-leaf-deep` / `text-ember-deep` fail contrast on paper. Reach for the `-ink` member. This is exactly the bug the fill/text split exists to prevent, and it happened once inside the generator itself.
- **Reading `-deep` as "the dark one".** `-deep` is a _fill_ for a dark CTA, sized to carry `text-cream`; it is never a label colour. The semantic accents had no `-ink` member until the tier gained one, which is how ~85 call sites reached for `-deep` and how `citrus-deep` shipped at **2.96:1** on the page ground and **2.68:1** on its own `bg-citrus/15` chip. On a _dark_ ground the vivid fill is still the right label colour (`text-leaf` on a sky panel), not the ink.
- **Checking contrast against a ground list you wrote by hand.** The app's own page ground is `cream-deep`, not `surface`, a mood chip sits on its `-bg` cell, and a tinted chip sits on the tint rather than the paper. Score against every ground the render produces and take the worst; if you are adding a background, classify it in [grounds.json](../resources/brand/grounds.json) — the build fails until you do.
- **Darkening a light fill instead of outlining it.** Legendary gold and uncommon green stay vivid and take a 2px `-ink` outline; the edge carries the contrast.
- **Raw Tailwind colors, default shadows, off-scale radii.** Every utility must resolve to a token. Enforced in CI by [scripts/check-raw-palette.mjs](../scripts/check-raw-palette.mjs).
- **`text-text-3` on body prose.** The `ink-3` tier is for labels/timestamps/metadata only, never wrapping a `<p>` of running text. Sweep `grep text-text-3` before merging.
- **Missing `tabular-nums` on stat displays.** Any big-number display must carry it so digits don't jitter as they change. The `.text-stat` / `.text-stat-sm` utilities include it, and so do the six `.type-*` styles.
- **`font-mono` on a number.** Numbers are sans everywhere outside the share-card prints and the operator's Pulse cards.
- **Lime text on an effort block.** It measures 3.9:1 on green. Text on a block is `cream` or `sky`, from `EFFORT_BLOCK_CLASS` in [effort.ts](../resources/js/lib/effort.ts).
- **Reaching for gradient text.** There is no `GradientText` primitive; it was swept once no screen used one. A display-sized number carries its own weight.
