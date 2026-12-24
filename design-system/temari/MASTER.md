# Design System Master File

> **LOGIC:** When building a specific page, first check `design-system/temari/pages/[page-name].md`.
> If that file exists, its rules **override** this Master file.
> If not, strictly follow the rules below.

---

**Project:** Temari, a running companion that compares every run with your own past runs
**Style:** Pewter, editorial + track
**Stack:** Inertia 2, React 19, TypeScript, Tailwind v4, lucide-react icons

This file owns **composition**: how screens are laid out, which face speaks, how a run row reads.
Token **values and mechanics** (the palette, fill/`-ink` split, derived grounds, contrast guards,
radius, elevation, motion) live in [docs/design-tokens.md](../../docs/design-tokens.md), and copy
lives in [docs/voice-and-tone.md](../../docs/voice-and-tone.md). If a rule here needs a token that
does not exist, add it there first.

---

## Global Rules

### Grounds

Two grounds, always. Every surface is checked on light **and** dark before it ships. Use the
ground-reactive semantic classes (`bg-background`, `bg-card`, `bg-secondary`, `text-foreground`,
`text-text-2`, `text-text-3`, `border-border`). Fixed-dark sky panels pin their text explicitly.

### Color Palette

Pewter is unchanged: sky (cold near-black), horizon (lime), cream (cold near-white), plus the
leaf / citrus / ember semantic hues. Values: [design-tokens.md § Colors](../../docs/design-tokens.md).

| Role       | Token                                                        | Notes                                                                                                  |
| ---------- | ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------ |
| CTA        | `bg-horizon` + `text-sky`                                    | Never white or `text-foreground` on lime                                                               |
| Page       | `bg-background`                                              |                                                                                                        |
| Stat tile  | `bg-secondary`                                               | A filled block inside a section                                                                        |
| Hero block | `EFFORT_BLOCK_CLASS`                                         | The day's effort color, dark for rest, empty days, History, Trends, Race and Profile, lime on race day |
| Card       | `bg-card`                                                    | Soft: no border, no shadow                                                                             |
| Divider    | `border-border`                                              | A hairline between rows inside a card                                                                  |
| Focus      | `.focus-ring` / `.focus-ring-on-sky` / `.focus-ring-top-bar` |                                                                                                        |

### Effort colors

Every hero, run row and plan bar carries its **effort**, and color means effort everywhere it marks a run.

| Effort  | Source                                       | Stripe / bar     |
| ------- | -------------------------------------------- | ---------------- |
| easy    | `SessionType::Easy`                          | `leaf`           |
| steady  | `SessionType::Long`, `SessionType::Tempo`    | `citrus`         |
| hard    | `SessionType::Interval`, `SessionType::Race` | `ember`          |
| rest    | `SessionType::Rest`                          | `border`, dashed |
| unknown | no plan match and no heart rate              | `border`, solid  |

A run's effort is its matched planned session's type. An unplanned run is classified from its
heart-rate zones (#1266). The fill carries the color; any label beside it uses the `-ink` member. A
block or bar with text **on** it uses the deeper block fill instead: cream on the plain green bar is
3.7:1. Text on a block is cream or `sky`, never lime.

### Typography

Three faces, one job each. No fourth face.

| Face              | Class        | Speaks                                                                                 |
| ----------------- | ------------ | -------------------------------------------------------------------------------------- |
| Fraunces italic   | `font-serif` | **Temari's voice lines** (the one-liner, the verdict headline) and **page titles**     |
| Plus Jakarta Sans | `font-sans`  | Everything else, **numbers included**, always with `tabular-nums`                      |
| JetBrains Mono    | `font-mono`  | Code in the catalogue, the wordmark, the share-card prints, the operator's Pulse cards |

- **Six text styles** ([design-tokens.md § Type scale](../../docs/design-tokens.md)): `.type-hero`,
  `.type-figure`, `.type-title`, `.type-voice`, `.type-body`, `.type-label`. New UI uses no other
  size. Some components still carry the older `.text-*` roles; do not add more.
- **Section headings are sans** and sentence case, never Fraunces.
- A voice line is at most two lines of what Temari says. Anything longer is prose, and prose is sans.
- **Hero number:** each section leads with **one** large number. Its unit and target sit beside it at
  label size: `32.3 / 27.9 km`. In a page's hero the unit is `EffortHero`'s `unit`, on the figure's
  baseline in `.type-title`: `5.0 km`, never in the side text (`5.0` beside "km in 39:10"). A word or
  a clock time has no unit. Every other number in the section is a plain stat line beneath it;
  tiles are for secondary numbers only, and only once two or more sit side by side (see Stat tiles).
- A number never wraps. If a hero number and its target do not fit one line at 375px, drop the
  target to its own label line rather than shrinking the number.
- **One title per page.** No eyebrow repeats the page's name above its headline; an eyebrow there
  carries a fact or is left out.

### Spacing

The `--pad-*` roles and section rhythm in [design-tokens.md § Spacing](../../docs/design-tokens.md).

### Shadow Depths

Flat by default. Sections have no elevation. `shadow-e2` and up stay reserved for floating UI,
sheets and modals.

---

## Component Catalogue

`/devtools/design` is the living catalogue: every reusable component with its named states, a
variant matrix read from the cva maps, and a copyable usage snippet, each drawn on the light and the
dark ground side by side. Check it before building UI, so a screen reaches for the existing
component instead of hand-rolling a near copy.

- An entry is a co-located `*.examples.tsx` beside the component, discovered by
  [entries.ts](../../resources/js/components/catalogue/entries.ts); its shape is `CatalogueEntry` in
  [catalogue.ts](../../resources/js/lib/catalogue.ts).
- In scope: all of `ui/` and `temari/`, the app-shell banners, and every component used on two or more
  screens from two or more call sites. [structure.test.ts](../../resources/js/test/structure.test.ts)
  fails for one without an examples file, or whose examples never use one of its component exports.
- A state that reads shared props passes them as `sharedProps`; one that opens an overlay sets
  `overlay`, so the overlay opens inside its own ground frame.
- Show only what a product screen uses. A variant no caller uses is deleted, not catalogued.

## Component Specs

### Colour hero

`temari/EffortHero` opens a page: the ring gauge, one figure, up to three facts, Temari's line.

| Day             | Block                                                                                 | Figure                                                             |
| --------------- | ------------------------------------------------------------------------------------- | ------------------------------------------------------------------ |
| Session         | its effort color                                                                      | km run, or km to run                                               |
| Rest            | dark, sleepy face, dotted day ring                                                    | the word "rest"                                                    |
| Race day        | lime, the only lime block                                                             | goal time                                                          |
| Missed session  | today's own color, the missed one as a row inside with "move it"                      | today's                                                            |
| No plan         | dark, neutral face                                                                    | this week's km, with a "set up a plan" button                      |
| No runs         | dark, sleepy face                                                                     | none, with a "sync now" button                                     |
| History         | dark                                                                                  | the newest week's km, or the viewed month's under its month arrows |
| Trends          | dark, the long-term load line as its gauge                                            | today's long-term load                                             |
| Race            | dark, the target facing the supported time over a line with the gap; lime on race day | the two times, one size, `type-figure` scaled to fit               |
| A finished race | dark, a whole ring                                                                    | the finish time                                                    |
| Profile         | dark, a ring split by time in each heart rate zone                                    | all-time km                                                        |
| One run         | its effort color, the run's name on top (`heading`)                                   | distance in km, then time, pace, heart rate                        |

- `temari/RingGauge` is the gauge: today on the outer ring, the week on the inner one. A dotted track
  has nothing to fill; a solid one has not started. Its numbers are always printed beside it.
- `run/RunRing` takes its place on the run page (`gauge`): one arc per km around the route, a faster km
  thicker, one unbroken ring past 12 km. It uses the same `RING_STROKES`, so every ring on a block
  color keeps its contrast. The run's place captions it, since where a run happened is a highlight.
- Plan's hero is the selected day: no ring, a first line naming the day and its verdict, and the day's
  actions on it. A skipped day is dark, like rest.
- Trends' hero has no single day, so its block is dark. The long-term load line stands where the ring does, over the
  value now. Records and one record are pushed pages of Trends: a title or the time, then soft cards, no hero.
- `temari/FaceRing` is the ring for a page with no day to fill: dotted with nothing to show, whole once something is
  done, or split into colored parts. A small part is only a dot, so a card below prints every share.
- One hero per page, at the top, inside a `.page-hero` wrapper: full width behind the top bar on a
  phone, in the column from 900px. The bar over it is bare and takes the block's text color.

### Sections

- Below the hero, a page is a column of **soft cards** (`ui/card`) on the page ground.
- A section opens with a sentence-case sans title, then its number or voice line, then detail.
- **No card inside a card.**
- Detail most visits skip is a `ui/FoldCard`: one row with a title and a line of detail, closed on
  arrival, opened by a tap. The row states a fact, not just a label. `findable` keeps its content in
  the document for find-in-page and in-page links.

### Stat tiles

- Two or more side-by-side numbers go in tiles: `bg-secondary`, `rounded-sm`, no border, no shadow.
- A tile holds one label and one number.
- The icon and label sit on top and the number below them, in the same two styles as the Trends
  record tiles: `ui/StatTile` sets the label `type-label` and the number `type-title`. A unit sits
  beside the number at label size and drops to its own line when the tile is too narrow. A three-up
  tile row falls back to two columns below 360px (`grid-cols-2 min-[360px]:grid-cols-3`).
- A lone secondary number is a plain stat line, never a single tile. A section's hero number is
  never tiled either — it sits large and untiled above whatever follows.

### Run rows

- History's row (`run/RunListRow`) is two lines and never more. A tile in the run's effort color holds
  the weekday and the date; beside it the name and the km, then the place and the effort with the pace.
- **Where a run happened is a highlight of its row**: a pin and the most local part of the place in a
  `bg-secondary` pill. A long one is cut short; a run without one says "no place".
- A row on another page keeps a 3px effort stripe on the leading edge, square corners, colored per the
  effort table.
- The comparison **verdict stays a chip** (`holding`, `more work`, …). The stripe never encodes the
  verdict.

### Plan week strip

- Seven bars (`plan/DayCell`), shared by Home and Plan: height is the day's km against the week's
  longest day, color is effort. What was run is solid; what is planned is faint. Only today shows
  both, for what is left.
- One km above the bar: what was run, or what is planned from today on. A rest day is a flat line
  with no number.
- A past day that was not run, missed or skipped, is a hollow dashed bar at its planned height with
  no number. A day cut short is as tall as what was run.
- No status mark on the strip. The day's accessible name says its status in words. Today carries a
  lime ring.

### Calendar cells

- Seven full-width bars per week, under a row with the week's dates, km and runs that opens its recap.
- Each day is a bar, not a bordered box: bar height is the day's distance relative to the month's
  longest day (a minimum visible height keeps a short run legible), bar colour is effort per the
  effort table. The distance prints above the bar, the date below it.
  Mood does not appear on the grid — only as a word, in the multi-run sheet and the run detail.
- Several runs in one day stack the bar into one segment per run, bottom-up in the order they were
  run (earliest at the bottom), each segment sized to that run's own distance and coloured by that
  run's own effort, with a small gap between segments — never collapsed to one summed bar or the
  hardest effort's colour. The distance printed above the bar is still the day's total.
- A planned rest day with no run gets a dashed line; a day with no run and no plan gets a flat one,
  both over a muted date.
- Today's date carries a lime ring, never a fill.

### Buttons

- One `horizon` CTA per view at most. Secondary actions are ghost or outline.
- Connect buttons (Strava, Telegram) use the standard pill; the vendor logo stays as the icon.
- Login's connect is the page's one `horizon` CTA; every in-app Strava reconnect
  (zone banner, profile chip, sync button, demo modal) stays `outline`.
- Every tappable carries `.pressable`.
- A link inside running text takes the opacity dip only (`active:opacity-70`), so its text stays selectable.

### Lists

Notification and settings lists are flat rows, never a card per item. Settings groups its rows on three cards; each row states what is saved and opens in place, and every setting saves through one bar at the bottom of the screen.

### Bottom nav

Four tabs on the page ground, every one named, with a lime pill behind the active icon.

### Temari

Temari is the gauge in the hero, or a small mark beside one of Temari's own lines. Never a watermark behind text.

### Floating UI

Popovers, sheets and modals keep `surface-elev` + `shadow-e2`…`e4`
([design-tokens.md § Elevation](../../docs/design-tokens.md)).

---

## Style Guidelines

**Keywords:** one loud block, one loud number, soft cards, editorial voice

- The hero carries the color; what follows stays quiet.
- Lime is scarce: the CTA, the active nav item, "earned" states, the today marker, the day's progress
  ring and race day's hero.
- One atmospheric is sanctioned: the soft
  lime halo behind Temari on Onboarding's "you're connected" step, an earned moment.
- The share card art is exempt from these rules (see the card-art exemption in design-tokens.md).

### Page Pattern

1. The colour hero, or one page title (Fraunces italic) on a page without a day to show
2. Soft cards, each: title → number or voice line → tiles / rows
3. Bottom nav

---

## Anti-Patterns (Do NOT Use)

- ❌ A card nested inside a card
- ❌ An outline or shadow on a resting card
- ❌ Temari behind text
- ❌ A page name repeated above its headline
- ❌ Color as the only verdict or status signal
- ❌ Effort colors used for anything other than effort
- ❌ Mono or serif numbers
- ❌ Serif on multi-sentence prose
- ❌ Section headings in serif
- ❌ A fourth typeface
- ❌ A fill color used as text (use its `-ink`)
- ❌ Dropping the light ground or the dark ground

### Additional Forbidden Patterns

- ❌ **Emojis as icons.** Use lucide-react.
- ❌ **Layout-shifting hovers.** Press feedback is `.pressable` only.
- ❌ **Text under 11px** outside the card art.
- ❌ **Gradient text.**

---

## Pre-Delivery Checklist

Before delivering any UI code, verify:

- [ ] Checked on light **and** dark
- [ ] A new or changed reusable component has its `*.examples.tsx` up to date
- [ ] One hero or title at the top; soft cards below; no nested cards
- [ ] Every number in sans with `tabular-nums`; no number wraps at 375px
- [ ] Serif only on voice lines and page titles
- [ ] Every run row / plan bar shows its effort; verdicts and statuses are words or glyphs
- [ ] At most one `horizon` CTA in view
- [ ] `-ink` tokens for colored text; contrast guards pass (`composer gate`)
- [ ] Focus rings visible; `prefers-reduced-motion` respected
- [ ] No horizontal scroll at 375px; nothing hidden behind the bottom nav
- [ ] Responsive: 375px, 768px, 1280px, 2048px
