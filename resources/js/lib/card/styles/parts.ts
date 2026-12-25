import type { PrintFacts } from '@/lib/card/facts';
import type { PrintTone } from '@/lib/card/palette';

import { NEUTRAL_FACE } from '@/components/temari/TemariMascot';
import { tracePoints } from '@/lib/card/facts';
import {
    circle,
    fitRows,
    fitSize,
    group,
    lockup,
    measure,
    num,
    path,
    polylinePath,
    rect,
    text,
    type Font,
} from '@/lib/card/svg';
import { CARD_WIDTH } from '@/lib/card/types';
import {
    kmArcs,
    RING_R,
    RING_ROUTE_WIDTH,
    RING_WIDTH,
    ringRoute,
} from '@/lib/runRing';

/** Every card is a 4:5 page; only a long list of reps makes one taller. */
export const CARD_HEIGHT = 1350;
export const PAD = 68;
export const RIGHT = CARD_WIDTH - PAD;
export const INNER = CARD_WIDTH - 2 * PAD;
export const HEADER_Y = 98;
export const RADIUS = 68;

const FIGURE: Font = { weight: 800, tracking: -0.05 };
const UNIT: Font = { weight: 800, tracking: -0.02 };
export const FACT: Font = { weight: 700 };
export const FINE: Font = { weight: 600 };
const LABEL_SIZE = 40;
export const FINE_SIZE = 37;
const FACT_SIZE = 47;
export const SOFT = 0.85;
export const LOW_PILL_SIZE = 32;

const FACT_STEP = 64;
const FINE_STEP = 52;
const FIGURE_SIZE = 270;
const FIGURE_GAP = 76;
const PILL: Font = { weight: 800 };

/** The big figure and what it counts: the finish time on a race or a record, the distance otherwise. */
export function heroOf(facts: PrintFacts): {
    value: string;
    unit: string | null;
} {
    return isTimed(facts)
        ? { value: facts.time, unit: null }
        : { value: facts.km, unit: 'km' };
}

function isTimed(facts: PrintFacts): boolean {
    return facts.form === 'race' || facts.form === 'pr';
}

/** The lines beside the figure: whichever of distance and time it is not, then pace and heart rate. */
export function factLines(facts: PrintFacts): string[] {
    return [
        isTimed(facts) ? `${facts.km} km` : facts.time,
        ...(facts.pace === null ? [] : [`${facts.pace}/km`]),
        ...(facts.heartRate === null ? [] : [`${facts.heartRate} bpm`]),
    ];
}

/** What the run was, with its reps or blocks when it shows them. */
export function labelOf(facts: PrintFacts): string {
    return joined([facts.kind, facts.shape]);
}

export function joined(parts: Array<string | null>): string {
    return parts.filter((part) => part !== null).join(' · ');
}

export function extrasOf(facts: PrintFacts): string[] {
    return [
        ...(facts.elevation === null ? [] : [`${facts.elevation} m climb`]),
        ...(facts.weather === null ? [] : [facts.weather]),
    ];
}

/** The figure and its unit from x, their baseline at y, stepped down to the room they have. */
export function figure(
    value: string,
    unit: string | null,
    x: number,
    y: number,
    room: number,
    ink: string,
    nominal: { figure: number; unit: number },
): { svg: string; width: number } {
    const gap = 14;
    const width = (scale: number) =>
        measure(value, nominal.figure * scale, FIGURE) +
        (unit === null ? 0 : (gap + measure(unit, nominal.unit, UNIT)) * scale);
    const scale = Math.min(1, room / width(1));
    const size = nominal.figure * scale;

    return {
        svg:
            text(value, x, y, size, ink, FIGURE) +
            (unit === null
                ? ''
                : text(
                      unit,
                      x + measure(value, size, FIGURE) + gap * scale,
                      y,
                      nominal.unit * scale,
                      ink,
                      UNIT,
                  )),
        width: width(scale),
    };
}

/** The figure with its facts stacked against the right edge, the last on the figure's baseline. */
export function figureBlock(
    facts: PrintFacts,
    box: { left: number; right: number; y: number },
    ink: string,
    nominal: { figure: number; unit: number; fact: number } = {
        figure: FIGURE_SIZE,
        unit: 67,
        fact: FACT_SIZE,
    },
): string {
    const lines = factLines(facts);
    const factWidth = Math.max(
        ...lines.map((line) => measure(line, nominal.fact, FACT)),
    );
    const { value, unit } = heroOf(facts);
    const step = (nominal.fact / FACT_SIZE) * FACT_STEP;

    return (
        figure(
            value,
            unit,
            box.left,
            box.y,
            box.right - box.left - factWidth - FIGURE_GAP,
            ink,
            nominal,
        ).svg +
        lines
            .map((line, i) =>
                text(
                    line,
                    box.right,
                    box.y - (lines.length - 1 - i) * step,
                    nominal.fact,
                    ink,
                    { ...FACT, anchor: 'end' },
                ),
            )
            .join('')
    );
}

export function pillWidth(label: string, size = LABEL_SIZE): number {
    return measure(label, size, PILL) + size * 1.7;
}

/** The one word a card marks out, on its own pill from x, centred on cy. */
export function pill(
    label: string,
    x: number,
    cy: number,
    fill: string,
    ink: string,
    size = LABEL_SIZE,
): string {
    const height = size * 1.85;

    return (
        rect(x, cy - height / 2, pillWidth(label, size), height, {
            fill,
            radius: height / 2,
        }) + text(label, x + size * 0.85, cy + size * 0.35, size, ink, PILL)
    );
}

export interface Paint {
    ink: string;
    pillFill: string;
    pillInk: string;
}

/** What a tone sets on its own ground, and what it sets on paper. */
export function onGround(tone: PrintTone): Paint {
    return { ink: tone.ink, pillFill: tone.accent, pillInk: tone.accentInk };
}

/** The pill waits for the bottom of the card when a race name has taken the header. */
export function lowPill(facts: PrintFacts): string | null {
    return facts.raceName === null ? null : facts.pill;
}

/** The lockup, and against the right edge the race name, else the pill, else `label`. */
export function header(facts: PrintFacts, label: string, paint: Paint): string {
    const mark = lockup(PAD, HEADER_Y, 62, paint.ink);
    if (facts.raceName === null && facts.pill !== null) {
        return (
            mark.svg +
            pill(
                facts.pill,
                RIGHT - pillWidth(facts.pill),
                HEADER_Y,
                paint.pillFill,
                paint.pillInk,
            )
        );
    }
    const { rows, size } = fitRows(
        facts.raceName ?? label,
        LABEL_SIZE,
        INNER - mark.width - 60,
        2,
        FACT,
    );
    const step = size * 1.2;

    return (
        mark.svg +
        rows
            .map((row, i) =>
                text(
                    row,
                    RIGHT,
                    HEADER_Y + size * 0.35 + (i - (rows.length - 1) / 2) * step,
                    size,
                    paint.ink,
                    { ...FACT, anchor: 'end' },
                ),
            )
            .join('')
    );
}

interface BottomRow {
    left: string;
    right: string;
    pill: string | null;
}

/** What the run was with its extras, and where: one row when it all fits, two when it does not. */
export function bottomRows(facts: PrintFacts): BottomRow[] {
    const label = labelOf(facts);
    const extras = extrasOf(facts);
    const all = [label, ...extras].join(' · ');
    const place = placeOf(facts);
    const tag = lowPill(facts);
    const fits = (left: string) =>
        (tag === null ? 0 : pillWidth(tag, LOW_PILL_SIZE) + 24) +
            measure(left, FINE_SIZE, FINE) +
            (place === '' ? 0 : 48 + measure(place, FINE_SIZE, FINE)) <=
        INNER;
    if (fits(all)) return [{ left: all, right: place, pill: tag }];

    return fits(label)
        ? [
              { left: label, right: place, pill: tag },
              { left: extras.join(' · '), right: '', pill: null },
          ]
        : [
              { left: all, right: '', pill: tag },
              { left: place, right: '', pill: null },
          ];
}

function placeOf(facts: PrintFacts): string {
    return facts.place ?? (hasTrace(facts) ? '' : 'no route');
}

function hasTrace(facts: PrintFacts): boolean {
    return tracePoints(facts.polyline, 1, 1) !== null;
}

/** The figure, its facts and the bottom rows of the run and map cards; returns the figure's top. */
export function summary(
    facts: PrintFacts,
    paint: Paint,
): { svg: string; top: number } {
    const rows = bottomRows(facts);
    const last = CARD_HEIGHT - 81;
    const step = rows[0]?.pill == null ? FINE_STEP : FINE_STEP + 12;
    const baseline = last - 91 - (rows.length - 1) * step;
    let svg = figureBlock(
        facts,
        { left: PAD, right: RIGHT, y: baseline },
        paint.ink,
    );
    rows.forEach((row, i) => {
        const y = last - (rows.length - 1 - i) * step;
        const shift =
            row.pill === null ? 0 : pillWidth(row.pill, LOW_PILL_SIZE) + 24;
        if (row.pill !== null) {
            svg += pill(
                row.pill,
                PAD,
                y - FINE_SIZE * 0.35,
                paint.pillFill,
                paint.pillInk,
                LOW_PILL_SIZE,
            );
        }
        svg += text(
            row.left,
            PAD + shift,
            y,
            fitSize(row.left, FINE_SIZE, INNER - shift, FINE),
            paint.ink,
            { ...FINE, opacity: SOFT },
        );
        svg += text(row.right, RIGHT, y, FINE_SIZE, paint.ink, {
            ...FINE,
            opacity: SOFT,
            anchor: 'end',
        });
    });

    return { svg, top: baseline - FIGURE_SIZE * 0.72 };
}

export interface Route {
    d: string;
    bottom: number;
}

/** The run's trace fitted into a box at x,y, or null when there is nothing to draw. */
export function routeIn(
    facts: PrintFacts,
    x: number,
    y: number,
    width: number,
    height: number,
): Route | null {
    const points = tracePoints(facts.polyline, width, height);
    if (points === null) return null;

    return {
        d: polylinePath(points.map(([px, py]) => [px + x, py + y])),
        bottom: y + Math.max(...points.map(([, py]) => py)),
    };
}

/** Temari's neutral face in a 100-unit box of `size` centred on cx,cy. */
export function face(
    cx: number,
    cy: number,
    size: number,
    ink: string,
): string {
    const { eyes, eyeY, eyeR, smile, stroke } = NEUTRAL_FACE;

    return group(
        eyes.map((x) => circle(x, eyeY, eyeR, { fill: ink })).join('') +
            path(smile, { stroke: ink, strokeWidth: stroke }),
        {
            transform: `translate(${num(cx - size / 2)} ${num(cy - size / 2)}) scale(${num(size / 100)})`,
        },
    );
}

/** How far the ring's box is blown up for the face, as on the run page. */
const FACE_SCALE = 1.25;

/** The run page's ring, `size` wide and centred on cx,cy: an arc per km round the route, or round temari's face without one. */
export function ring(
    facts: PrintFacts,
    cx: number,
    cy: number,
    size: number,
    arc: string,
    ink: string,
): string {
    const arcs = kmArcs(facts.kms, facts.partialKm);
    const route = ringRoute(facts.polyline);
    const gauge =
        arcs.length === 0
            ? circle(50, 50, RING_R, { stroke: arc, strokeWidth: RING_WIDTH })
            : arcs
                  .map(({ d, width }) =>
                      path(d, { stroke: arc, strokeWidth: width }),
                  )
                  .join('');

    return (
        group(
            gauge +
                (route === null
                    ? ''
                    : path(route, {
                          stroke: ink,
                          strokeWidth: RING_ROUTE_WIDTH,
                      })),
            {
                transform: `translate(${num(cx - size / 2)} ${num(cy - size / 2)}) scale(${num(size / 100)})`,
            },
        ) + (route === null ? face(cx, cy, size * FACE_SCALE, ink) : '')
    );
}
