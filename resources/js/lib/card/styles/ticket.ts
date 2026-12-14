import type { PrintFacts } from '@/lib/card/facts';

import {
    CITRUS,
    CREAM,
    HORIZON,
    HORIZON_INK,
    INK,
    INK_3,
    INK_ON_SKY,
    LINE,
    SKY,
    SKY_DEEP,
    SURFACE_ELEV,
    readableInk,
} from '@/lib/card/palette';
import {
    badgesLine,
    captionGap,
    drawRoute,
    frame,
    heroCells,
    heroOf,
    MONO_BOLD,
    placeLine,
    rarityTag,
    routeIn,
    routeReach,
    statRow,
    TAG_CLEAR,
    type Frame,
} from '@/lib/card/styles/parts';
import {
    circle,
    doc,
    filledCells,
    fitSize,
    fittedCaption,
    group,
    line,
    lockup,
    measure,
    num,
    rect,
    text,
    VOICE_MARK_LIFT,
    voiceLine,
} from '@/lib/card/svg';
import { CARD_WIDTH, type CardAspect, type Cell } from '@/lib/card/types';

const FEED_ROUTE = 7;
const WINDOW = 280;
const MIN_WINDOW = 130;

interface Pass {
    x: number;
    width: number;
    pad: number;
    top: number;
    bottom: number;
    band: number;
}

/**
 * Style B — TICKET, the boarding pass. A high-contrast cream pass on the dark
 * mat: an ink band carrying the lockup, a mono hero, the route in a window, and
 * a tear-off foot whose barcode is the run's pace profile, km by km.
 *
 * A PR prints on a citrus "record pass" band. Rarity escalates through the
 * print: a rarity bar under the band, thicker at rare, from uncommon; from
 * epic the band itself in the rarity colour, which replaces the bar except
 * under a PR's citrus band; and a rarity border round the whole pass at
 * legendary.
 */
export function renderTicket(facts: PrintFacts, aspect: CardAspect): string {
    const f = frame(aspect);
    const x = f.story ? 80 : 60;
    const pass: Pass = {
        x,
        width: CARD_WIDTH - 2 * x,
        pad: x + 50,
        top: f.top,
        bottom: f.bottom,
        band: f.story ? 150 : 120,
    };

    let out = rect(0, 0, CARD_WIDTH, f.height, { fill: SKY_DEEP });
    out += rect(pass.x, pass.top, pass.width, pass.bottom - pass.top, {
        fill: CREAM,
        radius: 40,
    });
    if (facts.level >= 5) {
        out += rect(
            pass.x - 3,
            pass.top - 3,
            pass.width + 6,
            pass.bottom - pass.top + 6,
            { stroke: facts.rarityHex, strokeWidth: 6, radius: 42 },
        );
    }
    out += band(facts, f, pass);
    out += body(facts, f, pass);
    out += foot(facts, f, pass);

    return doc(CARD_WIDTH, f.height, out);
}

function band(facts: PrintFacts, f: Frame, pass: Pass): string {
    const { x, width, top } = pass;
    const height = pass.band;
    const right = CARD_WIDTH - pass.pad;
    const fill = bandFill(facts);
    const ink = fill === SKY ? CREAM : readableInk(fill);
    let svg = `<path d="M${x} ${top + 40}a40 40 0 0 1 40 -40h${width - 80}a40 40 0 0 1 40 40v${height - 40}h${-width}z" fill="${fill}"/>`;

    if (facts.level >= 2 && fill !== facts.rarityHex) {
        const bar = 4 + 2 * facts.level;
        svg += rect(x, top + height - bar, width, bar, {
            fill: facts.rarityHex,
        });
    }

    return (
        svg +
        lockup(pass.pad, top + height / 2, f.story ? 60 : 50, ink).svg +
        text(
            facts.form === 'pr' ? 'RECORD PASS' : 'RUN PASS',
            right,
            top + height / 2 - 6,
            f.story ? 28 : 24,
            fill === SKY ? HORIZON : ink,
            {
                weight: 700,
                tracking: 6,
                anchor: 'end',
            },
        ) +
        text(
            facts.serial,
            right,
            top + height / 2 + 30,
            f.story ? 22 : 20,
            fill === SKY ? INK_ON_SKY : ink,
            {
                tracking: 3,
                anchor: 'end',
            },
        )
    );
}

function bandFill(facts: PrintFacts): string {
    if (facts.form === 'pr') return CITRUS;

    return facts.level >= 4 ? facts.rarityHex : SKY;
}

function classOf(facts: PrintFacts): Cell {
    if (facts.form === 'race') return ['EVENT', facts.raceDistance ?? 'RACE'];
    if (facts.form === 'pr') return ['CLASS', 'PR'];

    return ['CLASS', facts.kind.replace(' RUN', '')];
}

function body(facts: PrintFacts, f: Frame, pass: Pass): string {
    const inner = pass.width - 100;
    const metaY = pass.top + pass.band + (f.story ? 70 : 55);
    let svg = statRow(
        filledCells([
            ['DATE', facts.dateShort],
            ['START', facts.clock],
            classOf(facts),
        ]),
        pass.pad,
        metaY,
        inner,
        { label: f.story ? 22 : 18, value: f.story ? 40 : 32 },
        { label: INK_3, value: INK },
    );

    let heroY = metaY + (f.story ? 120 : 90);
    if (!f.story && facts.flavor !== null) {
        const gap = captionGap(f);
        const top = metaY + 32 * 1.15 + gap + 30 * VOICE_MARK_LIFT;
        const voice = voiceLine(facts.flavor, pass.pad, top, inner, INK, 30);
        svg += voice.svg;
        heroY = Math.max(
            heroY,
            top + voice.height + gap + 15 + routeReach(FEED_ROUTE),
        );
    }
    svg += rarityTag(facts, CARD_WIDTH - pass.pad, heroY, f.story ? 22 : 18);

    const { value, km } = heroOf(facts);
    const heroSize = fitSize(
        value,
        f.story ? 260 : 190,
        f.story ? inner - 120 : 470,
        MONO_BOLD,
    );
    const heroFont = { ...MONO_BOLD, tracking: -heroSize * 0.04 };
    const baseline = heroY + heroSize * 0.86;
    svg += text(
        km ? 'DISTANCE' : 'FINISH',
        pass.pad,
        heroY,
        f.story ? 24 : 20,
        INK_3,
        {
            tracking: 4,
        },
    );
    svg += text(value, pass.pad - 8, baseline, heroSize, INK, heroFont);
    if (km) {
        svg += text(
            'KM',
            pass.pad + measure(value, heroSize, heroFont) + 10,
            baseline,
            f.story ? 56 : 44,
            HORIZON_INK,
            MONO_BOLD,
        );
    }

    const cellsY = heroY + heroSize;

    return (
        svg +
        (f.story
            ? storyWindow(facts, pass, cellsY + 30)
            : feedRoute(facts, pass, heroY, cellsY + 40))
    );
}

/** The story's route window, the voice line above it when it is on, then the stat row. */
function storyWindow(facts: PrintFacts, pass: Pass, top: number): string {
    const inner = pass.width - 100;
    let svg = '';
    let windowTop = top;
    if (facts.flavor !== null) {
        const gap = captionGap(frame('story'));
        const set = (value: string) =>
            voiceLine(value, pass.pad, top, inner, INK, 40);
        const voice = set(
            fittedCaption(
                facts.flavor,
                (value) => set(value).height <= WINDOW - MIN_WINDOW - gap,
            ),
        );
        svg += voice.svg;
        windowTop += voice.height + gap;
    }
    const height = Math.max(top + WINDOW - windowTop, MIN_WINDOW);

    svg += rect(pass.pad, windowTop, inner, height, {
        fill: SURFACE_ELEV,
        stroke: LINE,
        strokeWidth: 2,
        radius: 18,
    });
    const route = routeIn(
        facts,
        pass.pad + 40,
        windowTop + 25,
        inner - 80,
        height - 50,
    );
    svg +=
        route === null
            ? cancelled(pass.pad, windowTop, inner, height)
            : drawRoute(route, INK, 9, { casing: HORIZON });

    return (
        svg +
        statRow(
            heroCells(facts),
            pass.pad,
            windowTop + height + 70,
            inner,
            { label: 22, value: 52 },
            { label: INK_3, value: INK },
        )
    );
}

/** The feed card's route beside the hero, then the stat row under both. */
function feedRoute(
    facts: PrintFacts,
    pass: Pass,
    heroY: number,
    cellsY: number,
): string {
    const width = 260;
    const bottom = heroY + 205;
    const routeTop =
        facts.level >= 2
            ? Math.max(heroY - 15, heroY + TAG_CLEAR + routeReach(FEED_ROUTE))
            : heroY - 15;
    const height = bottom - routeTop;
    const left = pass.pad + 520;
    const route = routeIn(facts, left, routeTop, width, height);

    return (
        (route === null
            ? cancelled(left, routeTop, width, height)
            : drawRoute(route, INK, FEED_ROUTE, { casing: HORIZON })) +
        statRow(
            heroCells(facts),
            pass.pad,
            cellsY,
            pass.width - 100,
            { label: 18, value: 44 },
            { label: INK_3, value: INK },
        )
    );
}

/** No trace: the window is cancelled with a hatch and a band. */
function cancelled(
    x: number,
    y: number,
    width: number,
    height: number,
): string {
    let hatch = '';
    for (let offset = -height; offset < width; offset += 22) {
        hatch += line(x + offset, y + height, x + offset + height, y, INK_3, {
            width: 2,
            opacity: 0.25,
        });
    }
    const cy = y + height / 2;
    const label = 'NO ROUTE · NO GPS';
    const font = { weight: 700, tracking: 3 };
    const size = fitSize(label, 24, width - 40 - 3 * label.length, font);

    return (
        `<clipPath id="cancel"><rect x="${num(x)}" y="${num(y)}" width="${num(width)}" height="${num(height)}" rx="18"/></clipPath>` +
        group(hatch, { clip: 'url(#cancel)' }) +
        rect(x, cy - 26, width, 52, { fill: INK }) +
        text(label, x + width / 2, cy + size * 0.36, size, CREAM, {
            ...font,
            anchor: 'middle',
        })
    );
}

function foot(facts: PrintFacts, f: Frame, pass: Pass): string {
    const tear = pass.bottom - (f.story ? 260 : 200);
    const right = CARD_WIDTH - pass.pad;
    const caption = f.story ? 20 : 16;
    const captionY = tear + (f.story ? 205 : 170);
    const captionFont = { tracking: 3 };
    const paceCaption = 'PACE, KM BY KM';
    const placeRoom =
        right - pass.pad - measure(paceCaption, caption, captionFont) - 40;

    const svg =
        circle(pass.x, tear, 26, { fill: SKY_DEEP }) +
        circle(pass.x + pass.width, tear, 26, { fill: SKY_DEEP }) +
        line(pass.x + 40, tear, pass.x + pass.width - 40, tear, LINE, {
            width: 3,
            dash: '2 14',
            cap: 'round',
        });

    return (
        svg +
        barcode(
            facts.paceProfile,
            facts.serial,
            pass.pad,
            tear + 45,
            f.story ? 520 : 460,
            f.story ? 120 : 90,
            INK,
        ) +
        text(paceCaption, pass.pad, captionY, caption, INK_3, captionFont) +
        badgesLine(
            facts,
            right,
            tear + 80,
            f.story ? 22 : 18,
            300,
            HORIZON_INK,
            'end',
        ) +
        text(
            placeLine(facts, [], caption, placeRoom, captionFont.tracking),
            right,
            captionY,
            caption,
            INK_3,
            { ...captionFont, anchor: 'end' },
        )
    );
}

/**
 * The barcode: one bar per kilometre, wider the faster it was run, then one
 * per serial character, repeated out to forty bars.
 */
export function barcode(
    profile: number[],
    serial: string,
    x: number,
    y: number,
    width: number,
    height: number,
    fill: string,
): string {
    const seed = [
        ...profile.map((value) => 1 + Math.round(value * 3)),
        ...[...serial].map((char) => 1 + (char.charCodeAt(0) % 4)),
    ];
    const bars = Array.from(
        { length: Math.max(40, seed.length) },
        (_, i) => seed[i % seed.length] ?? 1,
    );
    const unit = width / bars.reduce((sum, bar) => sum + bar * 2, 0);

    let cx = x;
    let svg = '';
    for (const bar of bars) {
        svg += rect(cx, y, bar * unit, height, { fill });
        cx += bar * unit * 2;
    }

    return svg;
}
