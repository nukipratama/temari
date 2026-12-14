import type { PrintFacts } from '@/lib/card/facts';
import type { StickerInk, StickerStyle } from '@/lib/card/types';

import { STICKER_INK_HEX } from '@/lib/card/palette';
import { FIGURE, routeIn } from '@/lib/card/styles/parts';
import {
    circle,
    doc,
    fitSize,
    group,
    lockup,
    mark,
    measure,
    num,
    path,
    text,
    VOICE,
    voiceLine,
    wrap,
    type Font,
} from '@/lib/card/svg';

/**
 * The transparent stickers: glyphs only, in one ink, with nothing behind them.
 * Each draws inside a square box centred on its middle; the export crops the
 * file down to whatever was drawn.
 */

export const STICKER_BOX = 1200;

const CENTRE = STICKER_BOX / 2;
const ROOM = STICKER_BOX - 100;
const LABEL: Font = { weight: 500, tracking: 7 };

function stats(f: PrintFacts): Array<[string, string]> {
    return [
        ['DISTANCE', `${f.km} km`],
        ['PACE', `${f.pace}/km`],
        ['TIME', f.time],
    ];
}

function centredLockup(cy: number, size: number, ink: string): string {
    const { width } = lockup(0, 0, size, ink);

    return lockup(CENTRE - width / 2, cy, size, ink).svg;
}

function trace(
    f: PrintFacts,
    box: [number, number, number, number],
    ink: string,
    width: number,
): string {
    const route = routeIn(f, ...box);
    if (route === null) return '';

    return (
        path(route.d, { stroke: ink, strokeWidth: width }) +
        circle(route.start[0], route.start[1], width * 1.1, { fill: ink })
    );
}

function statsColumn(f: PrintFacts, ink: string): string {
    let svg = '';
    let y = 140;
    for (const [label, value] of stats(f)) {
        svg += text(label, CENTRE, y, 30, ink, { ...LABEL, anchor: 'middle' });
        svg += text(
            value,
            CENTRE,
            y + 140,
            fitSize(value, 140, ROOM, FIGURE),
            ink,
            {
                ...FIGURE,
                anchor: 'middle',
            },
        );
        y += 250;
    }

    return svg + centredLockup(y, 44, ink);
}

function routeStats(f: PrintFacts, ink: string): string {
    const cells = stats(f);
    const gap = 70;
    const nominal = 84;
    const natural = cells.map(([label, value]) =>
        Math.max(measure(value, nominal, FIGURE), measure(label, 24, LABEL)),
    );
    const total = natural.reduce((sum, each) => sum + each, 0);
    const scale = Math.min(1, (ROOM - gap * 2) / total);
    const size = nominal * scale;

    let svg = trace(f, [300, 100, 600, 560], ink, 9);
    let x = CENTRE - (total * scale + gap * 2) / 2;
    cells.forEach(([label, value], i) => {
        svg += text(label, x, 760, 24, ink, LABEL);
        svg += text(value, x, 860, size, ink, FIGURE);
        x += (natural[i] ?? 0) * scale + gap;
    });

    return svg + centredLockup(960, 40, ink);
}

function bigFigure(f: PrintFacts, ink: string): string {
    const size = fitSize(f.km, 420, 1000, FIGURE);
    const baseline = 120 + size * 0.75;
    const caption = `KM  ·  ${f.kind}  ·  ${f.time}`;
    const captionY = baseline + 90;
    const markSize = 54;
    const indent = markSize + 22;
    const width = indent + measure(caption, 30, LABEL);
    const left = CENTRE - width / 2;

    return (
        text(f.km, CENTRE, baseline, size, ink, {
            ...FIGURE,
            anchor: 'middle',
        }) +
        mark(left, captionY - 40, markSize, ink) +
        text(caption, left + indent, captionY, 30, ink, LABEL)
    );
}

function traceMark(f: PrintFacts, ink: string): string {
    return (
        trace(f, [150, 100, 900, 860], ink, 12) +
        mark(CENTRE - 32, 1010, 64, ink)
    );
}

const LINE_MEASURE = 560;
const LINE_ROWS = 6;

function line(f: PrintFacts, ink: string): string {
    if (f.flavor === null) return '';

    let size = 64;
    while (
        size > 12 &&
        wrap(f.flavor, size, LINE_MEASURE - size * 1.4, VOICE).length >
            LINE_ROWS
    ) {
        size -= 1;
    }

    return voiceLine(
        f.flavor,
        CENTRE - LINE_MEASURE / 2,
        100,
        LINE_MEASURE,
        ink,
        size,
        true,
        LINE_ROWS,
    ).svg;
}

const BUILDERS: Record<StickerStyle, (f: PrintFacts, ink: string) => string> = {
    stats: statsColumn,
    route: routeStats,
    figure: bigFigure,
    trace: traceMark,
    line,
};

/** The sticker's SVG at `scale` times its box. */
export function renderSticker(
    facts: PrintFacts,
    style: StickerStyle,
    ink: StickerInk,
    scale = 1,
): string {
    const side = STICKER_BOX * scale;

    return doc(
        side,
        side,
        group(BUILDERS[style](facts, STICKER_INK_HEX[ink]), {
            transform: `scale(${num(scale)})`,
        }),
    );
}
