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
    SURFACE_ELEV,
    readableInk,
} from '@/lib/card/palette';
import {
    badgesLine,
    drawRoute,
    heroCells,
    heroOf,
    MONO_BOLD,
    placeLine,
    rarityTag,
    routeIn,
    statRow,
} from '@/lib/card/styles/parts';
import {
    cardDoc,
    circle,
    filledCells,
    fitSize,
    group,
    line,
    lockup,
    measure,
    num,
    rect,
    text,
    truncate,
    type CardDrawing,
} from '@/lib/card/svg';
import { CARD_WIDTH, type Cell } from '@/lib/card/types';

const WINDOW = 280;
const NOTCH = 26;

interface Pass {
    x: number;
    width: number;
    pad: number;
    top: number;
    band: number;
}

/**
 * Style B — TICKET, the boarding pass. A high-contrast cream pass, cut out on
 * its own: an ink band carrying the lockup, a mono hero, the route in a
 * window, and a tear-off foot whose barcode is the run's pace profile, km by
 * km.
 *
 * A PR prints on a citrus "record pass" band. Rarity escalates through the
 * print: a rarity bar under the band, thicker at rare, from uncommon; from
 * epic the band itself in the rarity colour, which replaces the bar except
 * under a PR's citrus band; and a rarity border round the whole pass at
 * legendary.
 */
export function renderTicket(facts: PrintFacts): CardDrawing {
    const x = 80;
    const pass: Pass = {
        x,
        width: CARD_WIDTH - 2 * x,
        pad: x + 50,
        top: 0,
        band: 150,
    };
    const content = body(facts, pass);
    const tear = content.bottom + 140;
    const height = tear + 260;

    let out = rect(pass.x, pass.top, pass.width, height, {
        fill: CREAM,
        radius: 40,
    });
    out += band(facts, pass);
    if (facts.level >= 5) {
        out += rect(pass.x + 3, pass.top + 3, pass.width - 6, height - 6, {
            stroke: facts.rarityHex,
            strokeWidth: 6,
            radius: 37,
        });
    }
    out += content.svg;
    out += foot(facts, pass, tear);

    const box = { x: pass.x, y: pass.top, width: pass.width, height };
    const cut =
        `<mask id="pass">${rect(box.x, box.y, box.width, box.height, { fill: '#fff', radius: 40 })}` +
        circle(pass.x, tear, NOTCH, { fill: '#000' }) +
        circle(pass.x + pass.width, tear, NOTCH, { fill: '#000' }) +
        '</mask>';

    return cardDoc(box, group(out, { mask: 'url(#pass)' }), cut);
}

function band(facts: PrintFacts, pass: Pass): string {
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

    const mark = lockup(pass.pad, top + height / 2, 60, ink);
    const nameFont = { weight: 700, tracking: 6 };

    return (
        svg +
        mark.svg +
        text(
            truncate(
                passName(facts),
                28,
                right - pass.pad - mark.width - 40,
                nameFont,
            ),
            right,
            top + height / 2 - 6,
            28,
            fill === SKY ? HORIZON : ink,
            { ...nameFont, anchor: 'end' },
        ) +
        text(
            facts.serial,
            right,
            top + height / 2 + 30,
            22,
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

/** The band's name for the pass: a workout's full label, else a run or record pass. */
function passName(facts: PrintFacts): string {
    if (isWorkout(facts)) return facts.kind;

    return facts.form === 'pr' ? 'RECORD PASS' : 'RUN PASS';
}

function isWorkout(facts: PrintFacts): boolean {
    return facts.workout !== null && facts.form !== 'race';
}

function classOf(facts: PrintFacts): Cell {
    if (facts.form === 'race') return ['EVENT', facts.raceDistance ?? 'RACE'];
    if (isWorkout(facts)) return ['CLASS', facts.kind.split(' · ')[0] ?? ''];
    if (facts.form === 'pr') return ['CLASS', 'PR'];

    return ['CLASS', facts.kind.replace(' RUN', '')];
}

/** The meta row, the hero, the route window and the stat row; returns the stat row's baseline. */
function body(facts: PrintFacts, pass: Pass): { svg: string; bottom: number } {
    const inner = pass.width - 100;
    const metaY = pass.top + pass.band + 70;
    let svg = statRow(
        filledCells([
            ['DATE', facts.dateShort],
            ['START', facts.clock],
            classOf(facts),
        ]),
        pass.pad,
        metaY,
        inner,
        { label: 22, value: 40 },
        { label: INK_3, value: INK },
    );

    const heroY = metaY + 120;
    svg += rarityTag(facts, CARD_WIDTH - pass.pad, heroY, 22);

    const { value, km } = heroOf(facts);
    const heroSize = fitSize(value, 260, inner - 120, MONO_BOLD);
    const heroFont = { ...MONO_BOLD, tracking: -heroSize * 0.04 };
    const baseline = heroY + heroSize * 0.86;
    svg += text(km ? 'DISTANCE' : 'FINISH', pass.pad, heroY, 24, INK_3, {
        tracking: 4,
    });
    svg += text(value, pass.pad - 8, baseline, heroSize, INK, heroFont);
    if (km) {
        svg += text(
            'KM',
            pass.pad + measure(value, heroSize, heroFont) + 10,
            baseline,
            56,
            HORIZON_INK,
            MONO_BOLD,
        );
    }

    const windowTop = heroY + heroSize + 30;
    const statsY = windowTop + WINDOW + 70;

    return {
        svg:
            svg +
            routeWindow(facts, pass, windowTop) +
            statRow(
                heroCells(facts),
                pass.pad,
                statsY,
                inner,
                { label: 22, value: 52 },
                { label: INK_3, value: INK },
            ),
        bottom: statsY,
    };
}

/** The route in its window, or the window cancelled when there is no trace. */
function routeWindow(facts: PrintFacts, pass: Pass, top: number): string {
    const inner = pass.width - 100;
    const svg = rect(pass.pad, top, inner, WINDOW, {
        fill: SURFACE_ELEV,
        stroke: LINE,
        strokeWidth: 2,
        radius: 18,
    });
    const route = routeIn(
        facts,
        pass.pad + 40,
        top + 25,
        inner - 80,
        WINDOW - 50,
    );

    return (
        svg +
        (route === null
            ? cancelled(pass.pad, top, inner, WINDOW)
            : drawRoute(route, INK, 9, { casing: HORIZON }))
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

function foot(facts: PrintFacts, pass: Pass, tear: number): string {
    const right = CARD_WIDTH - pass.pad;
    const caption = 20;
    const captionY = tear + 205;
    const captionFont = { tracking: 3 };
    const paceCaption = 'PACE, KM BY KM';
    const placeRoom =
        right - pass.pad - measure(paceCaption, caption, captionFont) - 40;

    return (
        line(pass.x + 40, tear, pass.x + pass.width - 40, tear, LINE, {
            width: 3,
            dash: '2 14',
            cap: 'round',
        }) +
        barcode(
            facts.paceProfile,
            facts.serial,
            pass.pad,
            tear + 45,
            520,
            120,
            INK,
        ) +
        text(paceCaption, pass.pad, captionY, caption, INK_3, captionFont) +
        badgesLine(facts, right, tear + 80, 22, 300, HORIZON_INK, 'end') +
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
