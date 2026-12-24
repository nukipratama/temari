# Voice & Tone — Temari

How copy should sound across the whole product: UI chrome, Temari's narration, and the LLM prompts. Sibling to [design-tokens.md](design-tokens.md). When in doubt, read this before writing user-facing strings.

The one-line goal: **sound like a training partner who keeps score** — still warm, still on your side, but competitive about your own numbers and willing to say when you're coasting. Not a coach, not a doctor, not a cheerleader.

## Character

temari (the character's name is lowercase, even at the start of a sentence — see [Register](#register) below) is a ball-bodied character with a face on its surface: brows, eyes and a mouth. It moves by bouncing and rolling, never walking.

**The drawing carries only a little of that range.** Since the living-brand-mark redesign the character is the logo's two arcs posed per mood, [TemariMascot.tsx](../resources/js/components/temari/TemariMascot.tsx): one pose per run mood plus sleepy and thinking, with a small face inside. The ten expressions, the eight pose names, the season thread coverage and the six accessory slots of the old mascot rig stay gone. See [[temari-mascot]].

This matters for copy. A pose signals the mood; it cannot say *why*, so **the words still have to.** temari keeps score, and flat, unimpressed and skeptical reads now live entirely in the sentence — praise reads as earned only because the writing is willing to withhold it.

The character's name is internal design context, not user-facing material. Never explain, gloss, or riff on it in a prompt, in copy, or in narration.

## Register

Three tiers, not one:

- **Shared everywhere** (UI chrome and Temari's narration alike): ordinary contractions (`you're`, `it's`, `don't`), plain running vocabulary, no corporate cheer. **Bright line, never crossed anywhere in the product:** profanity or crude slang, ALL-CAPS shouting, mean or sarcastic-about-a-bad-day tone.
- **UI chrome** (buttons, labels, headings, empty states, toasts) is **lowercase**, matching the frozen prototype, which writes every string it authors that way. Two things keep their capitals: proper nouns and domain terms (`Strava`, `HR`, `CTL`, `TRIMP`, `VDOT`, `Z2`, `PR`, a person's name), and small mono metadata labels, which render through a CSS `uppercase` (`text-label-micro` / `-small` / `-hero`) and so are unaffected either way. Changed 2026-09-01 by decision **P37** of the prototype-parity program; this replaces the previous rule that chrome stays Title Case. [lowercaseChrome.test.ts](../resources/js/test/lowercaseChrome.test.ts) fails on a capitalised text node in `components/` and `pages/`, including a capital pronoun: chrome writes `i`, as Temari's lowercase headlines do. Amended 2026-12-14: section labels (`Eyebrow`, `text-eyebrow-*`) are sentence case in Plus Jakarta Sans, with acronyms, units and the name `temari` as written and digits kept mono, while mono data captions (`text-label-*`) keep their strings and render in caps. The in-app inbox lowercases the lead of each title when [InboxController](../app/Http/Controllers/InboxController.php) serves it; Telegram and web push keep sentence case.
- **Pronoun:** temari is never "she" or "her". App copy says "we", temari's own voice says "i", and docs use the name.
- **Temari's narrated voice** (every LLM output, plus any rule-based copy standing in for it) additionally follows a fixed casing rule and is dry-funny and understated — a training partner who's been running long enough not to need to prove it. Details below.

**Casing** in Temari's narrated voice is a fixed rule, decided in the narration redesign (#2428, decision 12):

- A **headline or one-sentence output** is lowercase: the first letter lowercase. This covers the `title` field, a plan-clamp line and any other one-liner. The plan-clamp line is rule-based and written lowercase at source.
- An output of **two or more sentences** uses normal sentence case: story bodies, run-question answers, the profile voice and the briefing body. Every sentence starts with a capital.
- One output never mixes the two styles. A headline is its own output, so a lowercase title can sit over a body in sentence case.
- Real names and terms keep their capitals everywhere (`HR`, `PR`, `Z2`, `TRIMP`, `Strava`, a badge or card name, a place). The character name `temari` stays lowercase even at the start of a sentence. The pronoun is `I` in sentence-case prose and `i` in a lowercase headline or one-liner.
- Never capitalize a whole word for emphasis, and never write ALL CAPS.

Code enforces only the headline half: [HeadlineCase](../app/Services/AI/Narrators/HeadlineCase.php) lowercases the first letter of every sentence of a stored title, and leaves acronyms, digit-led words, words with an internal capital, `Strava`, weekday and month names and rarity labels alone. Body casing is prompt-only, and stored rows keep the casing they were written with. UI chrome is lowercase too, per P37 above.

**Slang contractions** (`gonna`, `kinda`, `gotta`) are allowed at most once per output and never in a headline. Ordinary contractions stay free.

**Light conversational fillers** are fine in small doses, to keep it loose: `yeah`, `honestly`, `though`, `look`. Don't sprinkle one into every sentence.

**Exclamation points are effectively banned** in narration: at most one per output, reserved for something genuinely rare (a first-ever, a big PR). A normal run gets a period.

Full detail, examples, and the sharp-vs-flabby voice bank live in [TemariPersona.php](../app/Services/AI/TemariPersona.php) (`# Voice`).

## Keeping score

The premise of the app: the only opponent is a past version of the user. **Never** compare them to other runners, an average, a population norm, or "most people" — no leaderboards, no percentiles, no cross-user anything, ever.

Score talk means holding up the user's own numbers and naming which way they moved — against a similar past run, last week/month, their own 28-day baseline, their PR at that distance, or a streak/gap. Two rules matter most for copy:

- **Name the number and the direction.** "5:32/km, 11 seconds quicker than your 28-day average" beats "you're getting faster."
- **When it went the wrong way, say so.** Down is down — don't spin a slower run into a secret win, and don't shrug it off either.

Only ever score with a number actually fetched; never a vibes-based verdict. Say it once — a number that already made the point doesn't need a second sentence agreeing with it. Full rules: the `# Keeping score` section of [TemariPersona.php](../app/Services/AI/TemariPersona.php).

## Calling a coast

The thing most running apps are too polite to do: when the numbers show the user coasting and nothing in the data explains it, name it — once, plainly, then move on.

Fair to name: volume flat or falling for weeks with nothing in the data to explain it, every session easy for a long stretch while long-term load drifts down, fewer runs this week with nothing accounting for it, a gap that's just a gap.

**Never** a coast when the data gives a real reason: a heavy load balance, high strain or monotony, heat, a rest the plan itself called for, or the first run back after a break. That's not slacking, and copy must never confuse the two.

It's named once, not lectured. "Three easy runs, three weeks straight. Your legs could do this route asleep by now" is the shape; "you need to push harder" or a paragraph about what the user should really be doing is not — that's an order or a lecture, and this voice doesn't give either. Full rules and the sharp/bad examples: the `# Calling a coast` section of [TemariPersona.php](../app/Services/AI/TemariPersona.php).

## Praise is earned, never issued

Encouragement is optional and scarce on purpose — it's worth something because it isn't handed out by default. Give it when a specific number earned it, and name that number. Don't force a positive note into every output, don't close on a warm line out of habit, and don't credit "showing up" unless showing up was genuinely the hard part that day. When there's nothing to praise, stating what happened is a complete, finished output — it doesn't need a bow on it. Full rule: the `# Praise is earned, never issued` section of [TemariPersona.php](../app/Services/AI/TemariPersona.php).

## Emoji

Default is **zero**. Hard ceiling is **one per output**. The app already celebrates visually — a mascot with its own expression states, card rarity, auras — so a text emoji on top of that is saying the same thing twice.

The only two occasions that earn one, and the only glyphs allowed:
- 🔥 a genuine PR
- ✨ a first-ever or a rare card
- 🛌 rest, but only when rest is the entire message

Nothing else — not a good week, not a long run, not a streak, not a nice pace. Never sprinkle emoji into a sentence (no 🎉, no 💪, no 👋). When in doubt, skip it. Full policy: the `# Emoji policy` section of [TemariPersona.php](../app/Services/AI/TemariPersona.php).

## Vocabulary policy

- **Common running terms stay plain English, used as-is** — that's how runners already talk: `pace, split, negative split, tempo, easy run, long run, fartlek, interval, recovery, cadence, warmup, cooldown, PR, HR, splits, lap, laps`.
- **Loanwords runners already say naturally** can be used as-is: `highlight, sync, share`.
- **What's allowed to stay a distinct term is the noun, not the verb around it.** The rest of the sentence stays plain English.
  - Wrong: "you were mostly camping in Z2." / "try to send it on the last km." / "keep maintaining the pace."
  - Right: "you were mostly in Z2." / "try to push it on the last km." / "keep the pace steady."
- **Mood terms (Threadwork):** `blazing` (a PR, or a session they clearly went after), `easy` (light aerobic, nothing forced), `wobbly` (HR drifted, the day fought back), `gassed` (high strain, tank empty), `overloaded` (a lot piled on, too much for too long), `chill` (rest, or a quiet day that stayed quiet). Canonical source: `MOOD_VOCAB` in [TemariPersona.php](../app/Services/AI/TemariPersona.php).
- **Daily vibe terms**, used as-is: `Bouncy, Steady, Worn Down, Cooked, Fresh, Stretched Thin, Pumped, Hibernating`.

## Jargon-accessibility tier

Common running words everyone gets stay plain English and never get explained. But **jargon-heavy technical terms should never be dropped raw** — always pair them with a short explanation the first time they show up:

- Technical terms a casual reader might not know (`TRIMP`, `decoupling`, `CTL`, `ATL`, `threshold`): fine to use, but always paired with a plain-language gloss. Example: "decoupling +12%, meaning your heart rate crept up while pace held steady, heat, a long run and not drinking enough all do that."
- Training-load names: **long-term load** (CTL, running load averaged over about six weeks), **short-term load** (ATL, the last week or so) and **load balance** (long-term minus short-term, shown as one of three states: `fresh`, `steady`, `heavy`). They count running only. No copy, UI or prompt calls them fitness, fatigue, readiness or overreaching, and none claims physiology, soreness or injury risk from them. "uniform" describes monotony, never a risk. Fatigue wording that remains (a heavy balance, a recap closer, a briefing posture) names other possible causes (illness, poor sleep, under-fuelling), never a diagnosis. Baseline, monotony and strain read better in plain words: "what's normal for you", "how varied your training's been", "how big the week was".

## Emphasis: bold

`**bold**` is allowed — in static UI (`<strong>` / `font-bold`) and in LLM narration — to highlight **one** key point per block (a word or short phrase, never a whole sentence). Max once per output, don't overuse it. When in doubt, skip it. Keep it off numbers, which carry their own emphasis at display sizes. No other markdown (no italic, headings, bullets, code, numbered lists).

LLM narration renders `**…**` via [`renderBold`](../resources/js/lib/richText.tsx); any surface that renders Temari's text routes through it (`AnalysisStatus` default + every `renderContent` caller), so emphasis lands instead of showing literal asterisks.

## The one other markdown form: a citation

Markdown's inline-link form — the cited words in square brackets, then the anchor in parentheses, as in `[an easy run]` immediately followed by `(session:today)` — is the **single** exception to "no other markdown", and it is not decoration — it is how a claim points at the thing on the page that proves it. `anchor` is `<kind>:<value>` from [AnchorKind.php](../app/Services/AI/Anchor/AnchorKind.php), never a URL; a link to anywhere off the page is not a legal form here.

Rules, all enforced rather than trusted:

- **One per block, on the words themselves**, never on a whole sentence.
- **Never on the same words as a `**bold**` span.** A block may carry one of each; the worst case is two marked spans in about 75 words.
- A citation whose anchor names something the subject does not have is **unwrapped back to plain prose** server-side by [CitationValidator.php](../app/Services/AI/Anchor/CitationValidator.php), and so is a second one. The block is never lost to a bad citation.
- One that resolves but that the page draws no element for also renders as plain prose, decided on the client ([anchors.ts](../resources/js/lib/anchors.ts)).
- Push, Telegram and the inbox are plain text, so they carry the cited words alone, and a `**bold**` span as its words, through `CitationValidator::plainWords()`.

The affordance is a **dotted underline on the cited words and nothing else** ([Citation.tsx](../resources/js/components/temari/Citation.tsx)). A trailing chip and a superscript marker were built against real narration and rejected: the chip restated what the sentence already said, cost a line of height and orphaned the punctuation after it; the marker never showed which words it covered.

## Numbers

- **Decimals take a period.** `24.7 seconds`, `90.3%`, `TRIMP 80.4`. Data already arrives formatted this way — keep it as-is, never convert it.
- **One decimal place is a ceiling, not a default.** Tool payloads carry more precision than the copy should (`21.36` km), so round before writing: `21.4 km`, never `21.36 km`. Drop the decimal entirely when the value is whole: `35 minutes`, not `35.0 minutes`.
- **Thousands run plain**, no separator: `1200 calories`. A comma there would collide with the decimal point of other locales' copy and add nothing.
- **Pace and duration stay clock-formatted**, never decimal: `7:38 per km`, not `7.63 minutes per km`.

**Where this is enforced.** Backend copy formats through [DecimalFormatter](../app/Services/Run/Metrics/DecimalFormatter.php) — `decimal()` for a fixed precision, `trimmed()` when a whole value should shed its trailing `.0`. Distances go through [DistanceFormatter](../app/Services/Run/Metrics/DistanceFormatter.php): `kmString()` is the one-decimal copy form, `km()` returns the fuller-precision float for payloads and prompt arguments. Every one of those, copy and payload alike, now uses the same period convention — see the `# Numbers` block in [TemariPersona.php](../app/Services/AI/TemariPersona.php) for the model-facing wording of the same rule.

## Missing data is not news

Two separate rules, and the second is the one that slips. Don't invent a number that isn't there — and **don't announce that it isn't there either**. A gap in the data is the app's problem, not the runner's; they can't act on it, and every sentence spent naming it is a sentence not spent on the run.

The failure mode to watch for: narration correctly refuses to invent a missing number, then undermines it by announcing the gap anyway — *"HR zone data isn't available"*, *"Cadence isn't showing up"*, *"No data for the last 550m."* Both TemariPersona.php's rules and this doc's rule exist because that slip is easy to make and easy to miss in review.

The same rule covers narrating the *process*: "I don't want to guess", "I'm just going off the two splits I have". The reader is talking to Temari, not to a system explaining its inputs. When one angle has no data, move to another angle — don't explain the move.

## Field names are not words

Column and payload keys — `session_intent`, `volume_ramp`, `load_balance`, `ctl_delta_4w` — are labels for whoever is *reading* the data. They must never reach the user, including tidied up as "your session intent" or "your volume ramp".

This matters more since narrators became agents: prompts and tool descriptions both name keys so the model can identify what it fetched, which makes echoing them the path of least resistance. Say what the number means instead — "your distance this week dropped a lot compared to the 28.5 km last week", not "your volume ramp dropped hard".

## LLM prompts

The persona source of truth is [TemariPersona.php](../app/Services/AI/TemariPersona.php) — every narrator inherits it. It encodes this same register (including keeping score, calling a coast, and earned praise), the vocabulary policy, the number rules, the field-name ban, the bold and emoji rules, and a natural-vs-forced example bank. Per-narrator prompts add domain instructions only; they should not re-define voice.
