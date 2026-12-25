import type { PrintFacts } from '@/lib/card/facts';

import {
    CREAM,
    CREAM_DEEP,
    LINE,
    PRINT_TONES,
    SKY,
    type PrintTone,
} from '@/lib/card/palette';
import {
    CARD_HEIGHT,
    extrasOf,
    face,
    figureBlock,
    FINE,
    FINE_SIZE,
    header,
    INNER,
    labelOf,
    LOW_PILL_SIZE,
    lowPill,
    onGround,
    PAD,
    pill,
    pillWidth,
    RADIUS,
    RIGHT,
    routeIn,
    SOFT,
} from '@/lib/card/styles/parts';
import {
    cardDoc,
    circle,
    fitRows,
    group,
    line,
    path,
    rect,
    text,
    type CardDrawing,
} from '@/lib/card/svg';
import { CARD_WIDTH } from '@/lib/card/types';
import { computeBarWidth, paceScale, paceSecOf } from '@/lib/splits';

const CORNER = 88;
const NOTCH = 37;
const BAND = 170;
const FIGURE_Y = 446;
const WINDOW_TOP = 506;
const FOOT_ROW = 56;
const FOOT_PAD = 68;
const PACE_WIDTH = 460;
const PACE_HEIGHT = 128;
const TEXT_ROOM = INNER - PACE_WIDTH - 40;

type FootRow = { text: string; size: number } | { pill: string };

/** The boarding pass: a band in the run's colour, the figure, the route in a window, and a tear-off foot with a bar per km. */
export function renderPass(facts: PrintFacts): CardDrawing {
    const tone = PRINT_TONES[facts.tone];
    const bars = paceBars(facts);
    const rows = footRows(facts, bars === '' ? INNER : TEXT_ROOM);
    const footHeight = Math.max(PACE_HEIGHT, rows.length * FOOT_ROW);
    const tear = CARD_HEIGHT - 2 * FOOT_PAD - footHeight;
    const box = { x: 0, y: 0, width: CARD_WIDTH, height: CARD_HEIGHT };

    const body =
        rect(0, 0, CARD_WIDTH, CARD_HEIGHT, { fill: CREAM }) +
        rect(0, 0, CARD_WIDTH, BAND, { fill: tone.ground }) +
        header(facts, labelOf(facts), onGround(tone)) +
        figureBlock(facts, { left: PAD, right: RIGHT, y: FIGURE_Y }, SKY) +
        routeWindow(facts, tone, tear - 58 - WINDOW_TOP) +
        line(PAD, tear, RIGHT, tear, LINE, { width: 6, dash: '18 14' }) +
        bars +
        foot(rows, tone, tear + FOOT_PAD, footHeight, bars === '');
    const cut =
        `<mask id="pass">${rect(0, 0, CARD_WIDTH, CARD_HEIGHT, { fill: '#fff', radius: CORNER })}` +
        circle(0, tear, NOTCH, { fill: '#000' }) +
        circle(CARD_WIDTH, tear, NOTCH, { fill: '#000' }) +
        '</mask>';

    return cardDoc(box, group(body, { mask: 'url(#pass)' }), cut);
}

function routeWindow(
    facts: PrintFacts,
    tone: PrintTone,
    height: number,
): string {
    const pad = 60;
    const route = routeIn(
        facts,
        PAD + pad,
        WINDOW_TOP + pad,
        INNER - 2 * pad,
        height - 2 * pad,
    );

    return (
        rect(PAD, WINDOW_TOP, INNER, height, {
            fill: CREAM_DEEP,
            radius: RADIUS,
        }) +
        (route === null
            ? face(
                  CARD_WIDTH / 2,
                  WINDOW_TOP + height / 2,
                  height * 1.7,
                  tone.onPaper,
              )
            : path(route.d, { stroke: tone.onPaper, strokeWidth: 14 }))
    );
}

/** A bar per km, taller the faster it was run on the run page's own scale. */
function paceBars(facts: PrintFacts): string {
    const count = facts.kms.length;
    if (count < 3) return '';
    const { fastest, slowest } = paceScale(facts.kms);
    const pitch = Math.min(58, PACE_WIDTH / count);
    const width = pitch * 0.62;
    const bottom = CARD_HEIGHT - FOOT_PAD;

    return facts.kms
        .map((km, i) => {
            const share = computeBarWidth(paceSecOf(km), fastest, slowest);
            const height = (share / 90) * PACE_HEIGHT;

            return rect(PAD + i * pitch, bottom - height, width, height, {
                fill: SKY,
                radius: Math.min(width / 2, 10),
            });
        })
        .join('');
}

/** When and where, then whatever the band had no room for, each row whole within `room`. */
function footRows(facts: PrintFacts, room: number): FootRow[] {
    const tag = lowPill(facts);
    const banded = facts.raceName !== null || facts.pill !== null;
    const place =
        facts.place === null
            ? null
            : fitRows(facts.place, FINE_SIZE, room, 2, FINE);
    const rows: FootRow[] = [
        {
            text: [facts.date, facts.clock]
                .filter((part) => part !== '')
                .join(', '),
            size: FINE_SIZE,
        },
        ...(place?.rows ?? []).map((row) => ({
            text: row,
            size: place?.size ?? FINE_SIZE,
        })),
    ];

    for (const part of [
        banded ? labelOf(facts) : '',
        extrasOf(facts).join(' · '),
    ]) {
        if (part === '') continue;
        const { rows: lines, size } = fitRows(part, FINE_SIZE, room, 2, FINE);
        rows.push(...lines.map((line) => ({ text: line, size })));
    }

    return tag === null ? rows : [...rows, { pill: tag }];
}

function foot(
    rows: FootRow[],
    tone: PrintTone,
    top: number,
    height: number,
    alone: boolean,
): string {
    const start = top + (height - rows.length * FOOT_ROW) / 2;

    return rows
        .map((row, i) => {
            const cy = start + (i + 0.5) * FOOT_ROW;
            if ('pill' in row) {
                return pill(
                    row.pill,
                    alone ? PAD : RIGHT - pillWidth(row.pill, LOW_PILL_SIZE),
                    cy + 4,
                    tone.ground,
                    tone.ink,
                    LOW_PILL_SIZE,
                );
            }

            return text(
                row.text,
                alone ? PAD : RIGHT,
                cy + row.size * 0.35,
                row.size,
                SKY,
                { ...FINE, opacity: SOFT, anchor: alone ? 'start' : 'end' },
            );
        })
        .join('');
}
