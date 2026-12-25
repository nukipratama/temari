import { MARK_ARCS, MARK_STROKE_WIDTH } from '@/components/TemariMark';
import { SANS } from '@/lib/card/palette';
import { CARD_WIDTH } from '@/lib/card/types';

/**
 * The drawing primitives the card styles share, plus the geometry they
 * need (a fitted route path and a contour ring) and real text measurement.
 *
 * Everything emitted is plain SVG a browser rasterises through an `Image` onto
 * a canvas, with no external images, so the canvas stays untainted and `toBlob`
 * works. A glyph advance is measured, so a box or budget is fitted to the text
 * that goes in it.
 */

export interface Font {
    weight?: number;
    /** Letter spacing per character, as a share of the font size. */
    tracking?: number;
}

/** Measuring at 1000px and dividing keeps the ratio stable enough to fit a size to a box in one step. */
const MEASURE_SIZE = 1000;

/** Plus Jakarta Sans sets every tabular figure at this advance, which a canvas cannot be asked for. */
export const DIGIT_ADVANCE = 0.6;

const DEFAULT_WEIGHT = 700;
const advances = new Map<string, number>();
let measureContext: CanvasRenderingContext2D | null | undefined;

function context(): CanvasRenderingContext2D | null {
    if (measureContext === undefined) {
        measureContext =
            document.createElement('canvas').getContext('2d') ?? null;
    }
    return measureContext;
}

/** Test seam: forget the measuring context and what it measured between tests. */
export function resetMeasureContext(): void {
    measureContext = undefined;
    advances.clear();
}

/** The width of a run with no digit in it at font-size 1. */
function glyphs(run: string, weight: number): number {
    const key = `${weight}|${run}`;
    const cached = advances.get(key);
    if (cached !== undefined) return cached;

    const ctx = context();
    let width = run.length * DIGIT_ADVANCE;
    if (ctx !== null) {
        ctx.font = `${weight} ${MEASURE_SIZE}px "${SANS}"`;
        width = ctx.measureText(run).width / MEASURE_SIZE;
    }

    advances.set(key, width);
    return width;
}

/** The exact width a string occupies at `size`, letter spacing included. */
export function measure(value: string, size: number, font: Font = {}): number {
    const weight = font.weight ?? DEFAULT_WEIGHT;
    const unit = (value.match(/\d+|\D+/g) ?? []).reduce(
        (sum, run) =>
            sum +
            (/^\d/.test(run)
                ? run.length * DIGIT_ADVANCE
                : glyphs(run, weight)),
        0,
    );

    return (unit + (font.tracking ?? 0) * value.length) * size;
}

/** The largest size up to `nominal` at which `value` still fits `available`. */
export function fitSize(
    value: string,
    nominal: number,
    available: number,
    font: Font = {},
): number {
    const unit = measure(value, 1, font);

    return unit <= 0 || available <= 0
        ? nominal
        : Math.min(nominal, available / unit);
}

/** Round to two decimals and drop the trailing zeros, to keep the SVG small. */
export function num(value: number): string {
    const formatted = value.toFixed(2);

    return formatted.includes('.')
        ? formatted.replace(/\.?0+$/, '')
        : formatted;
}

export function escape(value: string): string {
    return value
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&apos;');
}

type Attributes = Record<string, string | number | null | undefined>;

function tag(name: string, attributes: Attributes, inner?: string): string {
    let pairs = '';
    for (const [key, value] of Object.entries(attributes)) {
        if (value === null || value === undefined || value === '') continue;
        pairs += ` ${key}="${value}"`;
    }

    return inner === undefined
        ? `<${name}${pairs}/>`
        : `<${name}${pairs}>${inner}</${name}>`;
}

const TABULAR = 'font-variant-numeric:tabular-nums';

export function doc(
    width: number,
    height: number,
    body: string,
    defs = '',
): string {
    const defsBlock = defs === '' ? '' : `<defs>${defs}</defs>`;

    return (
        `<svg xmlns="http://www.w3.org/2000/svg" style="${TABULAR}" width="${width}" height="${height}" ` +
        `viewBox="0 0 ${width} ${height}">${defsBlock}${body}</svg>`
    );
}

/** A card's drawing: its svg and the height it exports at, 1080 wide. */
export interface CardDrawing {
    svg: string;
    height: number;
}

/** The card cut to `box` in its own units, exported 1080 wide and as tall as that box. */
export function cardDoc(
    box: { x: number; y: number; width: number; height: number },
    body: string,
    defs = '',
): CardDrawing {
    const height = Math.round((CARD_WIDTH * box.height) / box.width);
    const defsBlock = defs === '' ? '' : `<defs>${defs}</defs>`;

    return {
        svg:
            `<svg xmlns="http://www.w3.org/2000/svg" style="${TABULAR}" width="${CARD_WIDTH}" height="${height}" ` +
            `viewBox="${num(box.x)} ${num(box.y)} ${num(box.width)} ${num(box.height)}">${defsBlock}${body}</svg>`,
        height,
    };
}

export interface TextOptions extends Font {
    anchor?: 'start' | 'middle' | 'end';
    opacity?: number;
    transform?: string;
}

export function text(
    value: string,
    x: number,
    y: number,
    size: number,
    fill: string,
    options: TextOptions = {},
): string {
    // A label with nothing to say draws nothing. Guarding here rather than at
    // each style's call sites means no block can ship a caption
    // over an empty value.
    if (value.trim() === '') return '';

    return tag(
        'text',
        {
            x: num(x),
            y: num(y),
            'font-family': SANS,
            'font-size': num(size),
            'font-weight': options.weight ?? DEFAULT_WEIGHT,
            'text-anchor':
                options.anchor === undefined || options.anchor === 'start'
                    ? null
                    : options.anchor,
            'letter-spacing':
                options.tracking === undefined
                    ? null
                    : num(options.tracking * size),
            fill,
            'fill-opacity':
                options.opacity === undefined ? null : num(options.opacity),
            transform: options.transform,
        },
        escape(value),
    );
}

/** The mark's strokes start this share of its box in from the edge. */
const MARK_INSET = 0.07;

/** The real `TemariMark` in one ink, its 100-unit box placed at x,y and scaled to `size`. */
export function mark(x: number, y: number, size: number, ink: string): string {
    return group(
        tag(
            'g',
            {
                fill: 'none',
                stroke: ink,
                'stroke-width': MARK_STROKE_WIDTH,
                'stroke-linecap': 'round',
            },
            tag('path', { d: MARK_ARCS.outer }) +
                tag('path', { d: MARK_ARCS.inner }),
        ),
        {
            transform: `translate(${num(x)} ${num(y)}) scale(${num(size / 100)})`,
        },
    );
}

const WORDMARK: Font = { weight: 800, tracking: -0.01 };

/** The mark, then "temari", both centred on `cy`, the mark's ink starting at x. */
export function lockup(
    x: number,
    cy: number,
    size: number,
    ink: string,
): { svg: string; width: number } {
    const fontSize = size * 0.7;
    const left = x - size * MARK_INSET;
    const word = left + size * 1.27;

    return {
        svg:
            mark(left, cy - size / 2, size, ink) +
            text('temari', word, cy + fontSize * 0.34, fontSize, ink, WORDMARK),
        width: word - x + measure('temari', fontSize, WORDMARK),
    };
}

/** Greedy word wrap against measured widths. */
export function wrap(
    value: string,
    size: number,
    width: number,
    font: Font = {},
): string[] {
    const rows: string[] = [];
    let current = '';
    for (const word of value.trim().split(/\s+/)) {
        const candidate = current === '' ? word : `${current} ${word}`;
        if (current !== '' && measure(candidate, size, font) > width) {
            rows.push(current);
            current = word;
        } else {
            current = candidate;
        }
    }
    if (current !== '') rows.push(current);

    return rows;
}

/**
 * The rows a label sets in `width`: one row down to 80% of `nominal`, then as
 * many as `maxRows`, stepping down until every row fits.
 */
export function fitRows(
    value: string,
    nominal: number,
    width: number,
    maxRows: number,
    font: Font = {},
): { rows: string[]; size: number } {
    const single = fitSize(value, nominal, width, font);
    if (maxRows === 1 || single >= nominal * 0.8) {
        return { rows: [value], size: single };
    }
    for (let size = nominal; size > 1; size -= 1) {
        const rows = wrap(value, size, width, font);
        if (
            rows.length <= maxRows &&
            rows.every((row) => measure(row, size, font) <= width)
        ) {
            return { rows, size };
        }
    }

    return { rows: [value], size: single };
}

export interface ShapeOptions {
    fill?: string;
    stroke?: string;
    strokeWidth?: number;
    radius?: number;
    opacity?: number;
    strokeOpacity?: number;
    dash?: string;
}

export function rect(
    x: number,
    y: number,
    width: number,
    height: number,
    options: ShapeOptions = {},
): string {
    return tag('rect', {
        x: num(x),
        y: num(y),
        width: num(width),
        height: num(height),
        rx: options.radius === undefined ? null : num(options.radius),
        fill: options.fill ?? 'none',
        stroke: options.stroke,
        'stroke-width':
            options.strokeWidth === undefined ? null : num(options.strokeWidth),
        'stroke-dasharray': options.dash,
        'fill-opacity':
            options.opacity === undefined ? null : num(options.opacity),
        'stroke-opacity':
            options.strokeOpacity === undefined
                ? null
                : num(options.strokeOpacity),
    });
}

export function line(
    x1: number,
    y1: number,
    x2: number,
    y2: number,
    stroke: string,
    options: {
        width?: number;
        opacity?: number;
        dash?: string;
        cap?: string;
    } = {},
): string {
    return tag('line', {
        x1: num(x1),
        y1: num(y1),
        x2: num(x2),
        y2: num(y2),
        stroke,
        'stroke-width': num(options.width ?? 1),
        'stroke-opacity':
            options.opacity === undefined ? null : num(options.opacity),
        'stroke-dasharray': options.dash,
        'stroke-linecap': options.cap,
    });
}

export function circle(
    cx: number,
    cy: number,
    radius: number,
    options: ShapeOptions = {},
): string {
    return tag('circle', {
        cx: num(cx),
        cy: num(cy),
        r: num(radius),
        fill: options.fill ?? 'none',
        stroke: options.stroke,
        'stroke-width':
            options.strokeWidth === undefined ? null : num(options.strokeWidth),
        'fill-opacity':
            options.opacity === undefined ? null : num(options.opacity),
        'stroke-opacity':
            options.strokeOpacity === undefined
                ? null
                : num(options.strokeOpacity),
    });
}

export function path(d: string, options: ShapeOptions = {}): string {
    return tag('path', {
        d,
        fill: options.fill ?? 'none',
        stroke: options.stroke,
        'stroke-width':
            options.strokeWidth === undefined ? null : num(options.strokeWidth),
        'fill-opacity':
            options.opacity === undefined ? null : num(options.opacity),
        'stroke-opacity':
            options.strokeOpacity === undefined
                ? null
                : num(options.strokeOpacity),
        'stroke-dasharray': options.dash,
        'stroke-linecap': 'round',
        'stroke-linejoin': 'round',
    });
}

export function group(
    inner: string,
    options: { transform?: string; clip?: string; mask?: string } = {},
): string {
    return tag(
        'g',
        {
            transform: options.transform,
            'clip-path': options.clip,
            mask: options.mask,
        },
        inner,
    );
}

export type Point = [number, number];

/** A route path out of already-projected points. */
export function polylinePath(points: Point[], close = false): string {
    const [first, ...rest] = points;
    if (first === undefined) return '';

    let d = `M${num(first[0])},${num(first[1])}`;
    for (const [x, y] of rest) {
        d += `L${num(x)},${num(y)}`;
    }

    return close ? `${d}Z` : d;
}

/**
 * A deterministic 0..1 sequence from a linear congruential generator, so a
 * given seed always draws the same landscape.
 */
function seeded(seed: number): () => number {
    let state = seed * 9301 + 49297;

    return () => {
        state = (state * 9301 + 49297) % 233280;
        return state / 233280;
    };
}

/**
 * A closed, gently irregular ring for the map's contours: three summed
 * harmonics off a seeded sequence.
 */
export function closedLoop(
    cx: number,
    cy: number,
    rx: number,
    ry: number,
    seed: number,
    wobble = 0.16,
): string {
    const random = seeded(seed + 3);
    const amplitudes: [number, number, number] = [
        wobble,
        wobble * 0.6,
        wobble * 0.35,
    ];
    const harmonics: [number, number, number] = [
        2 + Math.trunc(random() * 3),
        4 + Math.trunc(random() * 3),
        7 + Math.trunc(random() * 3),
    ];
    const phases: [number, number, number] = [
        random() * 6.3,
        random() * 6.3,
        random() * 6.3,
    ];

    const points: Point[] = [];
    const steps = 46;
    for (let i = 0; i < steps; i++) {
        const theta = (i / steps) * Math.PI * 2;
        let magnitude = 1;
        for (const h of [0, 1, 2] as const) {
            magnitude +=
                amplitudes[h] * Math.sin(harmonics[h] * theta + phases[h]);
        }
        points.push([
            cx + Math.cos(theta) * rx * magnitude,
            cy + Math.sin(theta) * ry * magnitude,
        ]);
    }

    return polylinePath(points, true);
}

/**
 * The contour seed off the card's own serial (CRC-32), so a card always draws
 * the same landscape.
 */
export function serialSeed(serial: string): number {
    let crc = 0xffffffff;
    for (let i = 0; i < serial.length; i++) {
        crc ^= serial.charCodeAt(i);
        for (let bit = 0; bit < 8; bit++) {
            crc = crc & 1 ? (crc >>> 1) ^ 0xedb88320 : crc >>> 1;
        }
    }

    return ((crc ^ 0xffffffff) >>> 0) % 997;
}
