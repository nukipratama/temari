import type { PrintFacts } from '@/lib/card/facts';
import type { SplitsPayload } from '@/lib/card/types';

import { PRINT_TONES, type PrintTone } from '@/lib/card/palette';
import {
    averageStrength,
    bars,
    isQuiet,
    isWrapped,
    printedRows,
    rowPace,
    rowSize,
    sessionName,
    type Bar,
    type PrintedRow,
} from '@/lib/card/splits';
import {
    CARD_HEIGHT,
    figureBlock,
    FINE,
    FINE_SIZE,
    header,
    INNER,
    lowPill,
    onGround,
    PAD,
    pill,
    pillWidth,
    RIGHT,
    SOFT,
} from '@/lib/card/styles/parts';
import {
    cardDoc,
    fitSize,
    line,
    measure,
    num,
    rect,
    text,
    type CardDrawing,
    type Font,
} from '@/lib/card/svg';
import { CARD_WIDTH } from '@/lib/card/types';

const HEADING_Y = 276;
const HEADING_SIZE = 88;
const HEADING: Font = { weight: 800, tracking: -0.03 };
const PACE: Font = { weight: 800 };
const PACE_SIZE = 37;
const MIN_PACE_SIZE = 28;
const AXIS_SIZE = 30;
const BASELINE = 975;
const CHART = 490;
const FIGURE_SIZE = { figure: 216, unit: 67, fact: 47 };
const LIST_ROW = 62;

const REST_OPACITY = 0.2;
const QUIET_OPACITY = 0.12;
const BAR_OPACITY = 0.32;
const QUIET_TEXT = 0.7;

export interface Column {
    x: number;
    w: number;
    top: number;
    bar: Bar;
}

/** A warm-up or cool-down is a little wider than a rep or a km, and the part km as narrow as it was short. */
function weightOf(bar: Bar): number {
    if (isQuiet(bar.kind)) return 1.25;

    return bar.kind === 'partial' ? Math.max(0.4, bar.metres / 1000) : 1;
}

export function layoutColumns(
    list: Bar[],
    x: number,
    baseline: number,
    width: number,
    height: number,
): Column[] {
    const rest = list.length > 16 ? 8 : 16;
    const gap = list.length > 16 ? 5 : 13;
    const rests = list.filter((bar) => bar.kind === 'recovery').length;
    const room = width - gap * (list.length - 1) - rests * rest;
    const total = list.reduce(
        (sum, bar) => sum + (bar.kind === 'recovery' ? 0 : weightOf(bar)),
        0,
    );
    let cx = x;

    return list.map((bar) => {
        const w =
            bar.kind === 'recovery' ? rest : (weightOf(bar) * room) / total;
        const column = { x: cx, w, top: baseline - bar.strength * height, bar };
        cx += w + gap;

        return column;
    });
}

/** The session by its reps or blocks, else what the run was, with the pill a race name kept out of the header. */
function heading(facts: PrintFacts, tone: PrintTone): string {
    const value =
        facts.shape ??
        (facts.splits === null ? null : sessionName(facts.splits)) ??
        facts.kind;
    const tag = lowPill(facts);
    const room = INNER - (tag === null ? 0 : pillWidth(tag) + 40);

    return (
        text(
            value,
            PAD,
            HEADING_Y,
            fitSize(value, HEADING_SIZE, room, HEADING),
            tone.ink,
            HEADING,
        ) +
        (tag === null
            ? ''
            : pill(
                  tag,
                  RIGHT - pillWidth(tag),
                  HEADING_Y - HEADING_SIZE * 0.35,
                  tone.accent,
                  tone.accentInk,
              ))
    );
}

/** Where a race's average pace lies across its km bars, on their own scale. */
function averageOf(facts: PrintFacts, splits: SplitsPayload): number | null {
    return facts.form === 'race' && splits.mode === 'splits'
        ? BASELINE - averageStrength(splits) * CHART
        : null;
}

function averageLine(y: number, tone: PrintTone): string {
    return line(PAD, y, RIGHT, y, tone.accent, { width: 5, dash: '14 12' });
}

function fillOf(bar: Bar, tone: PrintTone): { fill: string; opacity?: number } {
    if (bar.fastest) return { fill: tone.accent };
    if (bar.kind === 'recovery') {
        return { fill: tone.ink, opacity: REST_OPACITY };
    }

    return {
        fill: tone.ink,
        opacity: isQuiet(bar.kind) ? QUIET_OPACITY : BAR_OPACITY,
    };
}

function skyline(columns: Column[], tone: PrintTone): string {
    return columns
        .map(({ x, w, top, bar }) =>
            rect(x, top, w, BASELINE - top, {
                ...fillOf(bar, tone),
                radius: Math.min(w / 2, 27),
            }),
        )
        .join('');
}

/** What stands under a bar: the rep or km number, a rep's own length when they differ, or the stretch's name. */
function axisLabel(row: PrintedRow, lengths: boolean): string {
    if (row.kind === 'warmup') return 'warm';
    if (row.kind === 'cooldown') return 'cool';

    return lengths && row.kind === 'rep' ? rowSize(row) : row.label;
}

/** A pace turned up over a bar too narrow for it. */
function turnedPace(row: PrintedRow, column: Column, ink: string): string {
    const x = column.x + column.w / 2 + PACE_SIZE * 0.35;
    const y = column.top - 18;

    return text(rowPace(row), x, y, PACE_SIZE, ink, {
        ...PACE,
        opacity: isQuiet(row.kind) ? QUIET_TEXT : undefined,
        transform: `rotate(-90 ${num(x)} ${num(y)})`,
    });
}

/** Each row's pace on its bar, turned up when the bars are too narrow for it, over what the bar was. */
function barLabels(
    rows: PrintedRow[],
    columns: Column[],
    tone: PrintTone,
    lengths: boolean,
    average: number | null,
): string {
    const main = columns.filter(({ bar }) => bar.kind !== 'recovery');
    const narrowest = Math.min(
        ...main
            .filter(({ bar }) => bar.kind !== 'partial')
            .map(({ w }) => w + 8),
    );
    const size = Math.min(
        ...rows.map((row) => fitSize(rowPace(row), PACE_SIZE, narrowest, PACE)),
    );
    const turned = size < MIN_PACE_SIZE;
    const clear = (y: number) =>
        average !== null && average < y + 12 && average > y - size
            ? average - 14
            : y;
    const axis = Math.min(
        ...rows
            .filter((row) => row.kind !== 'partial')
            .map((row) =>
                fitSize(axisLabel(row, lengths), AXIS_SIZE, narrowest, FINE),
            ),
    );

    return rows
        .map((row) => {
            const column = columns[row.from];
            if (column === undefined) return '';
            const cx = column.x + column.w / 2;
            const pace = rowPace(row);
            const opacity = isQuiet(row.kind) ? QUIET_TEXT : undefined;
            const upright =
                !turned && measure(pace, size, PACE) <= column.w + 14;

            return (
                (upright
                    ? text(pace, cx, clear(column.top - 18), size, tone.ink, {
                          ...PACE,
                          opacity,
                          anchor: 'middle',
                      })
                    : turnedPace(row, column, tone.ink)) +
                (row.kind === 'partial'
                    ? ''
                    : text(
                          axisLabel(row, lengths),
                          cx,
                          BASELINE + 42,
                          axis,
                          tone.ink,
                          { ...FINE, opacity: SOFT, anchor: 'middle' },
                      ))
            );
        })
        .join('');
}

/** A long race's chunk paces on brackets under its km bars. */
function chunkLabels(
    rows: PrintedRow[],
    columns: Column[],
    tone: PrintTone,
): string {
    return rows
        .map((row) => {
            const from = columns[row.from];
            const to = columns[row.to];
            if (from === undefined || to === undefined) return '';
            if (row.kind !== 'chunk') return turnedPace(row, from, tone.ink);
            const x1 = from.x;
            const x2 = to.x + to.w;
            const pace = rowPace(row);

            return (
                rect(x1, BASELINE + 18, x2 - x1, 6, {
                    fill: row.fastest ? tone.accent : tone.ink,
                    opacity: row.fastest ? undefined : BAR_OPACITY,
                    radius: 3,
                }) +
                text(
                    pace,
                    (x1 + x2) / 2,
                    BASELINE + 66,
                    fitSize(pace, PACE_SIZE, x2 - x1 + 6, PACE),
                    tone.ink,
                    { ...PACE, anchor: 'middle' },
                )
            );
        })
        .join('');
}

/** Above ten reps: the rows in two columns of name, length and pace, the fastest on the accent. */
function repList(rows: PrintedRow[], top: number, tone: PrintTone): string {
    const gutter = 40;
    const width = (INNER - gutter) / 2;
    const perColumn = Math.ceil(rows.length / 2);

    return rows
        .map((row, i) => {
            const x = PAD + Math.floor(i / perColumn) * (width + gutter);
            const y = top + (i % perColumn) * LIST_ROW;
            const baseline = y + LIST_ROW / 2 + FINE_SIZE * 0.35;
            const ink = row.fastest ? tone.accentInk : tone.ink;
            const opacity = isQuiet(row.kind) ? QUIET_TEXT : undefined;
            const inset = 20;

            return (
                (row.fastest
                    ? rect(x, y + 2, width, LIST_ROW - 4, {
                          fill: tone.accent,
                          radius: (LIST_ROW - 4) / 2,
                      })
                    : '') +
                text(
                    isQuiet(row.kind)
                        ? row.label
                        : `${row.label} · ${rowSize(row)}`,
                    x + inset,
                    baseline,
                    FINE_SIZE,
                    ink,
                    { ...FINE, opacity },
                ) +
                text(
                    rowPace(row),
                    x + width - inset,
                    baseline,
                    FINE_SIZE,
                    ink,
                    { ...PACE, opacity, anchor: 'end' },
                )
            );
        })
        .join('');
}

/** The run's reps or a race's kms as a skyline on the run's colour, the fastest bar in the accent. */
export function renderSplits(facts: PrintFacts): CardDrawing {
    const tone = PRINT_TONES[facts.tone];
    const splits = facts.splits ?? { mode: 'splits', segments: [] };
    const rows = printedRows(splits);
    const wrapped = isWrapped(splits);
    const columns = layoutColumns(bars(splits), PAD, BASELINE, INNER, CHART);
    const listed = wrapped ? Math.ceil(rows.length / 2) * LIST_ROW : 0;
    const height = CARD_HEIGHT + listed;
    const average = averageOf(facts, splits);

    let out = header(facts, facts.date, onGround(tone)) + heading(facts, tone);
    out += skyline(columns, tone);
    if (average !== null) out += averageLine(average, tone);
    if (wrapped) {
        out += repList(rows, BASELINE + 40, tone);
    } else if (rows.some((row) => row.kind === 'chunk')) {
        out += chunkLabels(rows, columns, tone);
    } else if (rows.length > 0) {
        out += barLabels(
            rows,
            columns,
            tone,
            splits.mode === 'reps' && sessionName(splits) === null,
            average,
        );
    }
    out += figureBlock(
        facts,
        { left: PAD, right: RIGHT, y: height - 76 },
        tone.ink,
        FIGURE_SIZE,
    );

    return cardDoc(
        { x: 0, y: 0, width: CARD_WIDTH, height },
        rect(0, 0, CARD_WIDTH, height, { fill: tone.ground }) + out,
    );
}
