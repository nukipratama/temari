import type { PrintFacts } from '@/lib/card/facts';
import type { SplitsPayload, StickerInk, StickerStyle } from '@/lib/card/types';

import { HORIZON, STICKER_INK_HEX } from '@/lib/card/palette';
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
import {
    FACT,
    figure,
    figureBlock,
    FINE,
    joined,
    ring,
    routeIn,
} from '@/lib/card/styles/parts';
import {
    doc,
    fitRows,
    fitSize,
    group,
    lockup,
    measure,
    num,
    path,
    rect,
    text,
    wrap,
    type Font,
} from '@/lib/card/svg';

/**
 * The transparent stickers: glyphs only, in one ink, with nothing behind them
 * and temari's name under the content. Each draws inside a square box; the
 * export crops the file down to whatever was drawn.
 */

export const STICKER_BOX = 1200;

const CENTRE = STICKER_BOX / 2;
const LOCKUP = 96;

function centredLockup(cy: number, size: number, ink: string): string {
    const { width } = lockup(0, 0, size, ink);

    return lockup(CENTRE - width / 2, cy, size, ink).svg;
}

function ringSticker(f: PrintFacts, ink: string): string {
    const width = 944;
    const left = CENTRE - width / 2;
    const size = 575;

    return (
        ring(f, CENTRE, 340, size, HORIZON, ink) +
        figureBlock(f, { left, right: left + width, y: 915 }, ink, {
            figure: 256,
            unit: 80,
            fact: 56,
        }) +
        lockup(left, 1047, LOCKUP, ink).svg
    );
}

function statsColumn(f: PrintFacts, ink: string): string {
    const nominal = { figure: 200, unit: 80 };
    const room = STICKER_BOX - 100;
    const cells: Array<[string, string, string | null]> = [
        ['distance', f.km, 'km'],
        ...(f.pace === null
            ? []
            : [['pace', f.pace, '/km'] satisfies [string, string, string]]),
        ['time', f.time, null],
    ];
    let y = 120;
    let svg = '';
    for (const [label, value, unit] of cells) {
        const { width } = figure(value, unit, 0, 0, room, ink, nominal);
        svg += text(label, CENTRE, y, 48, ink, { ...FACT, anchor: 'middle' });
        svg += figure(
            value,
            unit,
            CENTRE - width / 2,
            y + 188,
            room,
            ink,
            nominal,
        ).svg;
        y += 304;
    }

    return svg + centredLockup(y - 4, LOCKUP, ink);
}

function bigFigure(f: PrintFacts, ink: string): string {
    const left = 80;
    const drawn = figure(f.km, 'km', left, 420, STICKER_BOX - 160, ink, {
        figure: 480,
        unit: 80,
    });
    const name = lockup(left, 540, LOCKUP, ink);
    const caption = `${f.kind} · ${f.time}`;
    const size = 60;
    const right = Math.max(
        left + drawn.width,
        left + name.width + 76 + measure(caption, size, FACT),
    );

    return (
        drawn.svg +
        name.svg +
        text(caption, right, 540 + size * 0.35, size, ink, {
            ...FACT,
            anchor: 'end',
        })
    );
}

function routePlace(f: PrintFacts, ink: string): string {
    const side = 700;
    const route = routeIn(f, CENTRE - side / 2, 40, side, side);
    if (route === null) return '';

    let y = route.bottom + 40;
    let svg = path(route.d, { stroke: ink, strokeWidth: 20 });
    const [place, region] = f.placeLines ?? [null, null];
    for (const [value, nominal, font, opacity] of [
        [place, 52, FACT, undefined],
        [region, 45, FINE, 0.8],
    ] as const) {
        if (value === null) continue;
        const { rows, size } = fitRows(value, nominal, 900, 2, font);
        for (const row of rows) {
            y += nominal * 1.25;
            svg += text(row, CENTRE, y, size, ink, {
                ...font,
                opacity,
                anchor: 'middle',
            });
        }
    }

    return svg + centredLockup(y + 88, 77, ink);
}

const LINE_WIDTH = 1088;
const LINE_SIZE = 62;
const LINE_HEIGHT = 1100;
const LINE_FONT: Font = { weight: 650 };
const LINE_LEADING = 1.42;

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

/** Temari's line as a justified paragraph, stepped down until all of it stands over the name. */
function line(f: PrintFacts, ink: string): string {
    if (f.flavor === null) return '';
    const caption = f.flavor;
    const left = CENTRE - LINE_WIDTH / 2;
    const rowsAt = (size: number) => wrap(caption, size, LINE_WIDTH, LINE_FONT);
    const heightAt = (size: number) =>
        rowsAt(size).length * size * LINE_LEADING + size * 3;

    let size = LINE_SIZE;
    while (size > 12 && heightAt(size) > LINE_HEIGHT) {
        size -= 1;
    }
    const rows = rowsAt(size);
    const step = size * LINE_LEADING;

    return (
        rows
            .map((row, i) => {
                const y = 40 + size + i * step;

                return i === rows.length - 1 || !row.includes(' ')
                    ? text(row, left, y, size, ink, LINE_FONT)
                    : justified(row, left, y, LINE_WIDTH, size, ink);
            })
            .join('') +
        lockup(left, 40 + rows.length * step + size * 1.5, size * 1.55, ink).svg
    );
}

const SPLIT_LEFT = (STICKER_BOX - LINE_WIDTH) / 2;
const SPLIT_TOP = 130;
const SPLIT_FOOT = 150;
const SPLIT_GAP = 60;
const MAX_BAR = 700;
/** The share of its column the fastest bar keeps, whatever follows the paces. */
const LEAST_BAR = 0.45;
const SPLIT_PACE = 0.68;
const SPLIT_NOTE = 0.48;
const SPLIT_AIR = 0.36;
const PACE: Font = { weight: 800 };
const REST_SHARE = 0.12;
const QUIET_BAR = 0.45;
const QUIET_TEXT = 0.7;

/** The rows in one column, two above ten reps, three above twenty. */
function splitColumns(
    rows: PrintedRow[],
    splits: SplitsPayload,
): PrintedRow[][] {
    const count = stickerColumns(splits);
    const perColumn = Math.ceil(rows.length / count);

    return Array.from({ length: count }, (_, c) =>
        rows.slice(c * perColumn, (c + 1) * perColumn),
    );
}

/** What follows a pace, only where the bar alone does not say it. */
function noteOf(row: PrintedRow, lengths: boolean): string {
    switch (row.kind) {
        case 'chunk':
            return `km ${row.from + 1}–${row.label}`;
        case 'km':
            return `km ${row.label}`;
        case 'partial':
            return `${row.label} km`;
        case 'rep':
            return lengths ? rowSize(row) : '';
        default:
            return row.label;
    }
}

/** A bar per printed row flush left with its pace after it, the fastest in lime and a thin line for each recovery. */
function splitBars(f: PrintFacts, ink: string): string {
    const splits = f.splits;
    if (splits === null) return '';
    const rows = printedRows(splits);
    const top = Math.max(
        0,
        ...rows
            .filter((row) => !isQuiet(row.kind) && row.kind !== 'partial')
            .map((row) => row.metres / row.seconds),
    );
    const columns = splitColumns(rows, splits);
    const session = sessionName(splits);
    const lengths = splits.mode === 'reps' && session === null;
    const rested = (row: PrintedRow) =>
        splits.segments[row.to + 1]?.kind === 'recovery';
    const natural = Math.max(
        ...columns.map((column) =>
            column.reduce(
                (total, row) => total + 1 + (rested(row) ? REST_SHARE : 0),
                0,
            ),
        ),
    );
    const width =
        (LINE_WIDTH - SPLIT_GAP * (columns.length - 1)) / columns.length;
    const strength = (row: PrintedRow) =>
        strengthOf(row.metres / row.seconds, top);
    const tail = (row: PrintedRow, step: number) => {
        const note = noteOf(row, lengths);

        return (
            step * SPLIT_AIR +
            measure(rowPace(row), step * SPLIT_PACE, PACE) +
            (note === ''
                ? 0
                : step * SPLIT_AIR * 0.7 +
                  measure(note, step * SPLIT_NOTE, FACT))
        );
    };
    const step = Math.min(
        columns.length === 3 ? 74 : columns.length === 2 ? 88 : 100,
        (STICKER_BOX - SPLIT_TOP - SPLIT_FOOT) / natural,
        ...rows.map(
            (row) => (width * (1 - LEAST_BAR * strength(row))) / tail(row, 1),
        ),
    );
    const barHeight = step * 0.76;
    const paceSize = step * SPLIT_PACE;
    const noteSize = step * SPLIT_NOTE;
    const gap = step * SPLIT_AIR;
    const longest = Math.min(
        MAX_BAR,
        ...rows.map((row) => (width - tail(row, step)) / strength(row)),
    );
    const summary = joined([session, `${f.km} km`, f.time]);
    let bottom = SPLIT_TOP;
    let svg = text(
        summary,
        SPLIT_LEFT,
        80,
        fitSize(summary, 52, LINE_WIDTH, FACT),
        ink,
        FACT,
    );

    columns.forEach((column, c) => {
        const x = SPLIT_LEFT + c * (width + SPLIT_GAP);
        let y = SPLIT_TOP;
        column.forEach((row, i) => {
            const quiet = isQuiet(row.kind);
            const height =
                row.kind === 'partial'
                    ? barHeight * Math.max(0.4, row.metres / 1000)
                    : barHeight;
            const length = strength(row) * longest;
            const cy = y + barHeight / 2;
            const opacity = quiet ? QUIET_TEXT : undefined;
            const paceX = x + length + gap;
            svg += rect(x, cy - height / 2, length, height, {
                fill: row.fastest ? HORIZON : ink,
                opacity: quiet ? QUIET_BAR : undefined,
                radius: Math.min(height / 2, step * 0.28),
            });
            svg += text(
                rowPace(row),
                paceX,
                cy + paceSize * 0.35,
                paceSize,
                ink,
                { ...PACE, opacity },
            );
            svg += text(
                noteOf(row, lengths),
                paceX + measure(rowPace(row), paceSize, PACE) + gap * 0.7,
                cy + paceSize * 0.35,
                noteSize,
                ink,
                { ...FACT, opacity: QUIET_TEXT },
            );
            y += step;
            if (i < column.length - 1 && rested(row)) {
                const line = step * REST_SHARE;
                svg += rect(x, y - (step - barHeight) / 2, step * 1.36, line, {
                    fill: ink,
                    opacity: 0.5,
                    radius: line / 2,
                });
                y += line;
            }
        });
        bottom = Math.max(bottom, y);
    });

    return svg + lockup(SPLIT_LEFT, bottom + 70, LOCKUP, ink).svg;
}

const BUILDERS: Record<StickerStyle, (f: PrintFacts, ink: string) => string> = {
    ring: ringSticker,
    stats: statsColumn,
    figure: bigFigure,
    trace: routePlace,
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
