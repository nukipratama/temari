import type { PrintFacts } from '@/lib/card/facts';
import type { SplitsPayload, StickerInk, StickerStyle } from '@/lib/card/types';

import { SANS, STICKER_INK_HEX } from '@/lib/card/palette';
import {
    isQuiet,
    printedRows,
    rowPace,
    rowSize,
    sessionName,
    stickerColumns,
    strengthOf,
    type PrintedRow,
} from '@/lib/card/splits';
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

const LINE_MEASURE = 900;
const LINE_ROWS = 8;
const LINE_FONT: Font = { family: SANS, weight: 600 };
const LINE_LEADING = 1.3;
const CAP_HEIGHT = 0.7;
const MARK_GAP = 0.3;
const MARK_DRAWN = 0.86;
const MARK_INSET = 0.07;

/** One row set across `width`, its words spread to both edges. */
function justified(
    row: string,
    x: number,
    y: number,
    width: number,
    size: number,
    ink: string,
): string {
    const words = row.split(' ');
    const widths = words.map((word) => measure(word, size, LINE_FONT));
    const gap =
        (width - widths.reduce((sum, each) => sum + each, 0)) /
        (words.length - 1);
    let cx = x;

    return words
        .map((word, i) => {
            const svg = text(word, cx, y, size, ink, LINE_FONT);
            cx += (widths[i] ?? 0) + gap;

            return svg;
        })
        .join('');
}

function line(f: PrintFacts, ink: string): string {
    if (f.flavor === null) return '';
    const caption = f.flavor;
    const indent = (size: number) => size * (CAP_HEIGHT + MARK_GAP);
    const rowsAt = (size: number) =>
        wrap(caption, size, LINE_MEASURE - indent(size), LINE_FONT);

    let size = 64;
    while (size > 12 && rowsAt(size).length > LINE_ROWS) {
        size -= 1;
    }

    const left = CENTRE - LINE_MEASURE / 2;
    const baseline = 100 + size * 0.8;
    const capHeight = size * CAP_HEIGHT;
    const markSize = capHeight / MARK_DRAWN;
    const x = left + indent(size);
    const width = LINE_MEASURE - indent(size);
    const rows = rowsAt(size);

    return (
        mark(
            left - markSize * MARK_INSET,
            baseline - capHeight / 2 - markSize / 2,
            markSize,
            ink,
        ) +
        rows
            .map((row, i) => {
                const y = baseline + i * size * LINE_LEADING;

                return i === rows.length - 1 || !row.includes(' ')
                    ? text(row, x, y, size, ink, LINE_FONT)
                    : justified(row, x, y, width, size, ink);
            })
            .join('')
    );
}

function box(x: number, y: number, width: number, height: number): string {
    return `M${num(x)},${num(y)}h${num(width)}v${num(height)}h${num(-width)}Z`;
}

function caret(cx: number, tip: number, size: number, ink: string): string {
    return path(
        `M${num(cx - size)},${num(tip - size * 1.2)}L${num(cx + size)},${num(tip - size * 1.2)}L${num(cx)},${num(tip)}Z`,
        { fill: ink },
    );
}

const SPLIT_TOP = 170;
const SUMMARY_BASELINE = 110;
const SUMMARY_SIZE = 40;
const UNIT = '/km';
const UNIT_FONT: Font = { weight: 500 };
const SPLIT_FOOT = 160;
const REST_STEP = 26;

interface SplitColumn {
    left: number;
    width: number;
    gutter: number;
    items: Array<PrintedRow | 'rest'>;
}

/** The rows in one column, two above ten reps, three above twenty, side by side, each with a tick after any rep a recovery follows. */
function splitColumns(
    rows: PrintedRow[],
    splits: SplitsPayload,
): SplitColumn[] {
    const count = stickerColumns(splits);
    const perColumn = Math.ceil(rows.length / count);
    const groups = Array.from({ length: count }, (_, c) =>
        rows.slice(c * perColumn, (c + 1) * perColumn),
    );

    return groups.map((group, c) => {
        const items: Array<PrintedRow | 'rest'> = [];
        group.forEach((row, i) => {
            items.push(row);
            if (
                i < group.length - 1 &&
                splits.segments[row.to + 1]?.kind === 'recovery'
            ) {
                items.push('rest');
            }
        });

        return count === 3
            ? { left: 12 + c * 392, width: 380, gutter: 60, items }
            : count === 2
              ? { left: 40 + c * 580, width: 540, gutter: 70, items }
              : { left: 120, width: 1000, gutter: 130, items };
    });
}

/** A bar per printed row with its pace at the bar's end, a caret on the fastest and a tick for each recovery. */
function splitBars(f: PrintFacts, ink: string): string {
    const splits = f.splits;
    if (splits === null) return '';
    const rows = printedRows(splits);
    const firm = rows.filter(
        (row) => !isQuiet(row.kind) && row.kind !== 'partial',
    );
    const top = Math.max(0, ...firm.map((row) => row.metres / row.seconds));
    const columns = splitColumns(rows, splits);
    const session = sessionName(splits);
    const lengthLabels = splits.mode === 'reps' && session === null;
    const labelOf = (row: PrintedRow) =>
        lengthLabels && row.kind === 'rep' ? rowSize(row) : row.label;

    const many = columns.length === 3 || rows.length / columns.length > 9;
    const step = many ? 66 : 80;
    const natural = Math.max(
        ...columns.map(({ items }) =>
            items.reduce(
                (total, item) => total + (item === 'rest' ? REST_STEP : step),
                0,
            ),
        ),
    );
    const fit = Math.min(1, (STICKER_BOX - SPLIT_TOP - SPLIT_FOOT) / natural);
    const rowH = step * fit;
    const figure =
        (columns.length === 3 ? 42 : many || columns.length > 1 ? 58 : 68) *
        fit;
    const barH = rowH * 0.62;
    const unitSize = figure * 0.55;
    const unitGap = figure * 0.1;
    const unitWidth = unitGap + measure(UNIT, unitSize, UNIT_FONT);
    const room =
        Math.max(
            0,
            ...rows.map((row) => measure(rowPace(row), figure, FIGURE)),
        ) +
        unitWidth +
        30;
    let bottom = SPLIT_TOP;
    const labelWidth =
        Math.max(
            0,
            ...rows.map((row) =>
                measure(labelOf(row), 30 * fit, { weight: 500, tracking: 2 }),
            ),
        ) + 20;
    let svg = text(
        [session, `${f.km} km`, f.time]
            .filter((part) => part !== null)
            .join(' · '),
        CENTRE,
        SUMMARY_BASELINE,
        SUMMARY_SIZE,
        ink,
        {
            ...LABEL,
            anchor: 'middle',
        },
    );

    for (const { left, width, items, ...column } of columns) {
        const gutter = Math.max(column.gutter, labelWidth);
        const maxLen = width - gutter - room - (columns.length === 3 ? 26 : 40);
        const x0 = left + gutter;
        let y = SPLIT_TOP;
        for (const item of items) {
            if (item === 'rest') {
                svg += path(box(x0, y + 4 * fit, 60, 8 * fit), { fill: ink });
                y += REST_STEP * fit;
                continue;
            }
            const h =
                item.kind === 'partial'
                    ? barH * Math.max(0.4, item.metres / 1000)
                    : barH;
            const len = Math.max(
                strengthOf(item.metres / item.seconds, top) * maxLen,
                20,
            );
            svg += isQuiet(item.kind)
                ? path(box(x0 + 3, y + 3, len - 6, h - 6), {
                      stroke: ink,
                      strokeWidth: 6,
                  })
                : path(box(x0, y, len, h), { fill: ink });
            svg += text(
                labelOf(item),
                left,
                y + h / 2 + 11 * fit,
                30 * fit,
                ink,
                {
                    weight: 500,
                    tracking: 2,
                },
            );
            const pace = rowPace(item);
            const baseline = y + h / 2 + figure * 0.34;
            const paceWidth = measure(pace, figure, FIGURE);
            svg += text(pace, x0 + len + 20, baseline, figure, ink, FIGURE);
            svg += text(
                UNIT,
                x0 + len + 20 + paceWidth + unitGap,
                baseline,
                unitSize,
                ink,
                UNIT_FONT,
            );
            if (item.fastest) {
                svg += caret(
                    x0 + len + 20 + paceWidth + unitWidth + 34,
                    y + h / 2 + 12 * fit,
                    12 * fit,
                    ink,
                );
            }
            y += rowH;
        }
        bottom = Math.max(bottom, y);
    }

    return svg + centredLockup(bottom + 80, 46, ink);
}

const BUILDERS: Record<StickerStyle, (f: PrintFacts, ink: string) => string> = {
    stats: statsColumn,
    route: routeStats,
    figure: bigFigure,
    trace: traceMark,
    line,
    splitbars: splitBars,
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
