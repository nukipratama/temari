import type { PrintFacts } from '@/lib/card/facts';

import { CREAM, HORIZON, INK_ON_SKY, SKY_DEEP } from '@/lib/card/palette';
import {
    averageStrength,
    bars,
    isQuiet,
    isWrapped,
    printedRows,
    rowPace,
    rowSize,
    rowText,
    type Bar,
    type PrintedRow,
} from '@/lib/card/splits';
import {
    CARD_FOOT,
    CARD_TOP,
    FIGURE,
    headingOf,
    heroCells,
    heroOf,
    MONO_BOLD,
    placeLine,
    statRow,
} from '@/lib/card/styles/parts';
import {
    cardDoc,
    fitSize,
    line,
    lockup,
    measure,
    num,
    rect,
    text,
    truncate,
    type CardDrawing,
    type Font,
} from '@/lib/card/svg';
import { CARD_WIDTH, type SplitsPayload } from '@/lib/card/types';

/**
 * Splits: the run's km splits or its reps as a skyline on the sky ground.
 * Each bar's height is its speed, the fastest in lime, warm-up and cool-down
 * dimmed; each printed number stands on its bar, flat when it fits and turned
 * up when it doesn't. A long run's chunk paces hang on brackets under the axis,
 * and a session of more than ten reps lists its numbers in two columns.
 */

const M = 80;
const W = CARD_WIDTH;
const LABEL: Font = { weight: 500, tracking: 3 };
const HEAD: Font = { weight: 700, tracking: 4 };
const QUIET_OPACITY = 0.32;

export interface Column {
    x: number;
    w: number;
    top: number;
    bar: Bar;
}

/** Columns as wide as their distance, with a floor so a recovery stays visible. */
export function layoutColumns(
    list: Bar[],
    x: number,
    baseline: number,
    width: number,
    height: number,
    gap: number,
): Column[] {
    const minW = 6;
    const room = width - gap * (list.length - 1);
    const total = list.reduce((sum, bar) => sum + bar.metres, 0);
    const narrow = list.filter((bar) => (bar.metres * room) / total < minW);
    const narrowMetres = narrow.reduce((sum, bar) => sum + bar.metres, 0);
    const unit = (room - narrow.length * minW) / (total - narrowMetres);
    let cx = x;

    return list.map((bar) => {
        const w = Math.max(minW, bar.metres * unit);
        const column = { x: cx, w, top: baseline - bar.strength * height, bar };
        cx += w + gap;

        return column;
    });
}

function heading(facts: PrintFacts, y: number): string {
    const size = 30;
    const dateSize = 26;
    const label = headingOf(facts);
    const tag = facts.form === 'pr' ? newBest(size) : null;
    const room =
        W -
        2 * M -
        measure(facts.dateLong, dateSize, { tracking: 2 }) -
        40 -
        (tag === null ? 0 : tag.width + 24);
    const shown = truncate(label, size, room, HEAD);

    return (
        text(shown, M, y, size, CREAM, HEAD) +
        (tag === null ? '' : tag.draw(M + measure(shown, size, HEAD) + 24, y)) +
        text(facts.dateLong, W - M, y, dateSize, INK_ON_SKY, {
            tracking: 2,
            anchor: 'end',
        })
    );
}

/** The lime "new best" tag a PR sets beside its heading. */
function newBest(size: number): {
    width: number;
    draw: (x: number, y: number) => string;
} {
    const font: Font = { weight: 700, tracking: 3 };
    const label = 'NEW BEST';
    const textSize = size * 0.8;
    const pad = size * 0.4;
    const width = measure(label, textSize, font) + 2 * pad;

    return {
        width,
        draw: (x, y) =>
            rect(x, y - size, width, size * 1.4, { fill: HORIZON, radius: 6 }) +
            text(label, x + pad, y, textSize, SKY_DEEP, font),
    };
}

/** The distance, or a PR's finish time with no unit. */
function hero(
    facts: PrintFacts,
    top: number,
    nominal: number,
): { svg: string; bottom: number } {
    const figure = heroOf(facts, facts.form === 'pr');
    const size = fitSize(figure.value, nominal, W - 2 * M - 160, FIGURE);
    const baseline = top + size * 0.78;

    return {
        svg:
            text(figure.value, M, baseline, size, CREAM, FIGURE) +
            (figure.km
                ? text(
                      'KM',
                      M + measure(figure.value, size, FIGURE) + 18,
                      baseline,
                      size * 0.2,
                      HORIZON,
                      MONO_BOLD,
                  )
                : ''),
        bottom: baseline + size * 0.06,
    };
}

/** A race's average pace as a dashed lime line across its km bars, on their own scale. */
function evenPace(
    facts: PrintFacts,
    splits: SplitsPayload,
    baseline: number,
    height: number,
): string {
    const y = baseline - averageStrength(splits) * height;

    return (
        line(M, y, W - M, y, HORIZON, { width: 3, dash: '10 8' }) +
        text(`AVG ${facts.pace}`, M, y - 12, 22, HORIZON, {
            weight: 700,
            tracking: 3,
        })
    );
}

function foot(facts: PrintFacts, y: number): string {
    const mark = lockup(M, y, 52, CREAM);
    const size = 22;

    return (
        mark.svg +
        text(
            placeLine(facts, [facts.serial], size, W - 2 * M - mark.width - 40),
            W - M,
            y + 10,
            size,
            INK_ON_SKY,
            { anchor: 'end', tracking: 2 },
        )
    );
}

function inkOf(row: { fastest: boolean; kind: PrintedRow['kind'] }): string {
    if (row.fastest) return HORIZON;

    return isQuiet(row.kind) ? INK_ON_SKY : CREAM;
}

function skyline(
    columns: Column[],
    splits: SplitsPayload,
    baseline: number,
    axisLabels: boolean,
): string {
    let svg = '';
    for (const { x, w, top, bar } of columns) {
        const quiet = isQuiet(bar.kind);
        svg += rect(x, top, w, baseline - top, {
            fill: bar.fastest
                ? HORIZON
                : bar.kind === 'recovery'
                  ? INK_ON_SKY
                  : CREAM,
            opacity: quiet ? QUIET_OPACITY : undefined,
            stroke: bar.fastest ? HORIZON : undefined,
            strokeWidth: bar.fastest ? 3 : undefined,
        });
    }
    const first = columns[0];
    const last = columns.at(-1);
    if (first === undefined || last === undefined) return svg;
    svg += line(first.x, baseline, last.x + last.w, baseline, INK_ON_SKY, {
        width: 3,
    });
    if (!axisLabels) return svg;

    const size = 20;
    const y = baseline + size + 12;
    let unit = 0;
    for (const { x, w, bar } of columns) {
        if (bar.kind === 'recovery' || bar.kind === 'partial') continue;
        if (bar.kind === 'rep' || bar.kind === 'km') unit += 1;
        const label =
            bar.kind === 'warmup'
                ? 'WU'
                : bar.kind === 'cooldown'
                  ? 'CD'
                  : String(unit);
        if (splits.mode === 'reps' && measure(label, size, LABEL) > w + 4)
            continue;
        svg += text(label, x + w / 2, y, size, INK_ON_SKY, {
            ...LABEL,
            anchor: 'middle',
        });
    }

    return svg;
}

/** Each printed row on its bar, flat when it fits and turned up when it doesn't; a chunk's pace hangs under the axis on a bracket. */
function standingLabels(
    rows: PrintedRow[],
    columns: Column[],
    size: number,
    baseline: number,
): string {
    let svg = '';
    for (const row of rows) {
        const ink = inkOf(row);
        const from = columns[row.from];
        const to = columns[row.to];
        if (from === undefined || to === undefined) continue;
        if (row.kind === 'chunk') {
            const x1 = from.x + 3;
            const x2 = to.x + to.w - 3;
            const y = baseline + 34;
            const pace = rowPace(row);
            svg += line(x1, y, x2, y, ink, { width: 2 });
            svg += line(x1, y - 8, x1, y, ink, { width: 2 });
            svg += line(x2, y - 8, x2, y, ink, { width: 2 });
            svg += text(
                pace,
                (x1 + x2) / 2,
                y + size + 6,
                fitSize(pace, size * 0.9, x2 - x1, MONO_BOLD),
                ink,
                { ...MONO_BOLD, anchor: 'middle' },
            );
            continue;
        }
        const value = rowText(row);
        const cx = from.x + from.w / 2;
        const cy = from.top - 14;
        if (measure(value, size, MONO_BOLD) <= from.w + 6) {
            svg += text(value, cx, cy, size, ink, {
                ...MONO_BOLD,
                anchor: 'middle',
            });
        } else {
            const x = cx + size * 0.36;
            svg += text(value, x, cy, size, ink, {
                ...MONO_BOLD,
                transform: `rotate(-90 ${num(x)} ${num(cy)})`,
            });
        }
    }

    return svg;
}

/** Above ten reps: the rows in two columns of rep, length and pace, the fastest on lime. */
function repList(
    rows: PrintedRow[],
    top: number,
    rowH: number,
    size: number,
): string {
    const gutter = 40;
    const colWidth = (W - 2 * M - gutter) / 2;
    const perColumn = Math.ceil(rows.length / 2);
    const fields = [
        { head: 'REP', x: 0, value: (row: PrintedRow) => row.label },
        {
            head: rows.some((row) => row.kind === 'rep' && row.by === 'time')
                ? 'TIME'
                : 'LENGTH',
            x: colWidth * 0.16,
            value: rowSize,
        },
        {
            head: 'PACE',
            x: colWidth * 0.44,
            value: (row: PrintedRow) => `${rowPace(row)}/km`,
        },
    ];
    let svg = '';

    for (let c = 0; c < 2; c++) {
        const cx = M + c * (colWidth + gutter);
        for (const field of fields) {
            svg += text(
                field.head,
                cx + field.x + 12,
                top,
                size * 0.62,
                INK_ON_SKY,
                LABEL,
            );
        }
        rows.slice(c * perColumn, (c + 1) * perColumn).forEach((row, i) => {
            const y = top + 16 + i * rowH;
            if (row.fastest) {
                svg += rect(cx, y + 3, colWidth, rowH - 6, {
                    fill: HORIZON,
                    radius: 8,
                });
            }
            const ink = row.fastest ? SKY_DEEP : inkOf(row);
            fields.forEach((field, f) => {
                const font = f === 2 ? MONO_BOLD : { weight: 500 };
                const room = (fields[f + 1]?.x ?? colWidth) - field.x - 12;
                const value = field.value(row);
                svg += text(
                    value,
                    cx + field.x + 12,
                    y + rowH * 0.5 + size * 0.36,
                    fitSize(value, size, room, font),
                    ink,
                    font,
                );
            });
        });
    }

    return svg;
}

const CHART = 600;

export function renderSplits(facts: PrintFacts): CardDrawing {
    const splits = facts.splits ?? { mode: 'splits', segments: [] };
    const rows = printedRows(splits);
    const wrapped = isWrapped(splits);
    const chunked = rows.some((row) => row.kind === 'chunk');

    const headingY = CARD_TOP + 60;
    let out = heading(facts, headingY);
    let y = CARD_TOP + 100;
    const figure = hero(facts, y, 220);
    out += figure.svg;
    y = figure.bottom + 60;
    out += statRow(
        heroCells(facts, facts.form === 'pr'),
        M,
        y,
        W - 2 * M,
        { label: 22, value: 50 },
        { label: INK_ON_SKY, value: CREAM },
    );
    y += 90;

    const rowH = 46;
    const listH = wrapped ? 16 + Math.ceil(rows.length / 2) * rowH + 40 : 0;
    const underAxis = chunked ? 90 : 50;
    const labelSize = 26;
    const labelRoom = wrapped
        ? 20
        : Math.max(
              0,
              ...rows.map((row) => measure(rowText(row), labelSize, MONO_BOLD)),
          ) + 24;
    const baseline = y + labelRoom + CHART;
    const columns = layoutColumns(
        bars(splits),
        M,
        baseline,
        W - 2 * M,
        CHART,
        8,
    );

    out += skyline(columns, splits, baseline, !chunked);
    if (facts.form === 'race' && splits.mode === 'splits') {
        out += evenPace(facts, splits, baseline, CHART);
    }
    out += wrapped
        ? repList(rows, baseline + underAxis + 30, rowH, 28)
        : standingLabels(rows, columns, labelSize, baseline);
    const lockupY = baseline + underAxis + listH + 86;
    out += foot(facts, lockupY);
    const height = Math.round(lockupY + 24 + CARD_FOOT);

    return cardDoc(
        { x: 0, y: 0, width: W, height },
        rect(0, 0, W, height, { fill: SKY_DEEP }) + out,
    );
}
