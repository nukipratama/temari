import { MARK_ARCS } from '@/components/TemariMark';
import { measure } from '@/lib/card/svg';
import { SAFE_BOTTOM, SAFE_TOP } from '@/lib/card/types';

interface Box {
    x0: number;
    y0: number;
    x1: number;
    y1: number;
}

interface Drawn {
    signature: string;
    label: string;
    box: Box;
    text: string | null;
    held: boolean;
}

type Matrix = [number, number, number, number, number, number];

const IDENTITY: Matrix = [1, 0, 0, 1, 0, 0];
const SLACK = 0.5;
const COORDINATES = new Set([
    'x',
    'y',
    'width',
    'height',
    'x1',
    'y1',
    'x2',
    'y2',
    'cx',
    'cy',
    'r',
    'rx',
    'd',
    'transform',
    'font-size',
    'stroke-width',
    'letter-spacing',
]);
const PATH_ARGUMENTS: Record<string, number> = {
    m: 2,
    l: 2,
    h: 1,
    v: 1,
    c: 6,
    s: 4,
    q: 4,
    t: 2,
    a: 7,
    z: 0,
};

function multiply(m: Matrix, n: Matrix): Matrix {
    return [
        m[0] * n[0] + m[2] * n[1],
        m[1] * n[0] + m[3] * n[1],
        m[0] * n[2] + m[2] * n[3],
        m[1] * n[2] + m[3] * n[3],
        m[0] * n[4] + m[2] * n[5] + m[4],
        m[1] * n[4] + m[3] * n[5] + m[5],
    ];
}

function transformOf(value: string | null): Matrix {
    let m = IDENTITY;
    for (const [, op, args] of (value ?? '').matchAll(
        /(translate|scale|rotate)\(([^)]*)\)/g,
    )) {
        const [a = 0, b, c = 0] = (args ?? '')
            .split(/[\s,]+/)
            .filter(Boolean)
            .map(Number);
        if (op === 'translate') m = multiply(m, [1, 0, 0, 1, a, b ?? 0]);
        if (op === 'scale') m = multiply(m, [a, 0, 0, b ?? a, 0, 0]);
        if (op === 'rotate') {
            const r = (a * Math.PI) / 180;
            const cx = b ?? 0;
            m = multiply(m, [1, 0, 0, 1, cx, c]);
            m = multiply(m, [
                Math.cos(r),
                Math.sin(r),
                -Math.sin(r),
                Math.cos(r),
                0,
                0,
            ]);
            m = multiply(m, [1, 0, 0, 1, -cx, -c]);
        }
    }

    return m;
}

function boxOf(points: Array<[number, number]>, pad = 0): Box {
    const xs = points.map(([x]) => x);
    const ys = points.map(([, y]) => y);

    return {
        x0: Math.min(...xs) - pad,
        y0: Math.min(...ys) - pad,
        x1: Math.max(...xs) + pad,
        y1: Math.max(...ys) + pad,
    };
}

function mapped(m: Matrix, box: Box): Box {
    const corners: Array<[number, number]> = [
        [box.x0, box.y0],
        [box.x1, box.y0],
        [box.x0, box.y1],
        [box.x1, box.y1],
    ];

    return boxOf(
        corners.map(([x, y]): [number, number] => [
            m[0] * x + m[2] * y + m[4],
            m[1] * x + m[3] * y + m[5],
        ]),
    );
}

function numberOf(element: Element, name: string): number {
    return Number(element.getAttribute(name) ?? 0);
}

function pathPoints(d: string): Array<[number, number]> {
    const tokens =
        d.match(/[a-zA-Z]|-?(?:\d+\.?\d*|\.\d+)(?:e[-+]?\d+)?/g) ?? [];
    const points: Array<[number, number]> = [];
    let x = 0;
    let y = 0;
    let startX = 0;
    let startY = 0;
    let command = 'M';
    let i = 0;
    while (i < tokens.length) {
        const token = tokens[i] ?? '';
        if (/[a-zA-Z]/.test(token)) {
            command = token;
            i++;
            if (command.toLowerCase() === 'z') {
                x = startX;
                y = startY;
            }
            continue;
        }
        const lower = command.toLowerCase();
        const relative = command === lower;
        const args = tokens
            .slice(i, i + (PATH_ARGUMENTS[lower] ?? 2))
            .map(Number);
        i += PATH_ARGUMENTS[lower] ?? 2;
        const ox = relative ? x : 0;
        const oy = relative ? y : 0;
        if (lower === 'h') {
            x = (args[0] ?? 0) + ox;
        } else if (lower === 'v') {
            y = (args[0] ?? 0) + oy;
        } else {
            for (let p = lower === 'a' ? 5 : 0; p + 1 < args.length; p += 2) {
                points.push([(args[p] ?? 0) + ox, (args[p + 1] ?? 0) + oy]);
            }
            x = (args.at(-2) ?? 0) + ox;
            y = (args.at(-1) ?? 0) + oy;
        }
        points.push([x, y]);
        if (lower === 'm') {
            startX = x;
            startY = y;
            command = relative ? 'l' : 'L';
        }
    }

    return points;
}

function textBox(element: Element, value: string): Box {
    const x = numberOf(element, 'x');
    const y = numberOf(element, 'y');
    const size = numberOf(element, 'font-size');
    const width = measure(value, size, {
        family: element.getAttribute('font-family') ?? undefined,
        weight: numberOf(element, 'font-weight'),
        italic: element.getAttribute('font-style') === 'italic',
        tracking: numberOf(element, 'letter-spacing'),
    });
    const anchor = element.getAttribute('text-anchor');
    const left =
        anchor === 'middle' ? x - width / 2 : anchor === 'end' ? x - width : x;
    const descent = /[gjpqy,;()/]/.test(value) ? 0.22 : 0;

    return {
        x0: left,
        y0: y - 0.75 * size,
        x1: left + width,
        y1: y + descent * size,
    };
}

function signatureOf(element: Element): string {
    const attributes = [...element.attributes]
        .filter((attribute) => !COORDINATES.has(attribute.name))
        .map((attribute) => `${attribute.name}=${attribute.value}`)
        .join(' ');

    return `${element.tagName} ${attributes} ${element.textContent ?? ''}`;
}

function shapeBox(element: Element): Box {
    const stroke = numberOf(element, 'stroke-width') / 2;
    switch (element.tagName) {
        case 'rect':
            return boxOf(
                [
                    [numberOf(element, 'x'), numberOf(element, 'y')],
                    [
                        numberOf(element, 'x') + numberOf(element, 'width'),
                        numberOf(element, 'y') + numberOf(element, 'height'),
                    ],
                ],
                stroke,
            );
        case 'circle':
            return boxOf(
                [[numberOf(element, 'cx'), numberOf(element, 'cy')]],
                numberOf(element, 'r') + stroke,
            );
        case 'line':
            return boxOf(
                [
                    [numberOf(element, 'x1'), numberOf(element, 'y1')],
                    [numberOf(element, 'x2'), numberOf(element, 'y2')],
                ],
                stroke,
            );
        default:
            return boxOf(pathPoints(element.getAttribute('d') ?? ''), stroke);
    }
}

function isMark(group: Element): boolean {
    const paths = [...group.querySelectorAll('path')].map((path) =>
        path.getAttribute('d'),
    );

    return (
        paths.length > 0 &&
        paths.every((d) => d === MARK_ARCS.outer || d === MARK_ARCS.inner)
    );
}

function walk(node: Element, m: Matrix, doc: Document, out: Drawn[]): void {
    for (const child of node.children) {
        if (child.tagName === 'defs' || child.tagName === 'clipPath') continue;
        const local = multiply(m, transformOf(child.getAttribute('transform')));
        if (child.tagName === 'g') {
            const clip = /url\(#([^)]+)\)/.exec(
                child.getAttribute('clip-path') ?? '',
            )?.[1];
            const clipRect =
                clip === undefined
                    ? null
                    : doc.querySelector(`[id="${clip}"] rect`);
            if (clipRect !== null) {
                out.push({
                    signature: `clip ${clip}`,
                    label: `the ${clip} clip`,
                    box: mapped(local, shapeBox(clipRect)),
                    text: null,
                    held: false,
                });
            } else if (isMark(child)) {
                out.push({
                    signature: 'mark',
                    label: 'a mark',
                    box: mapped(local, { x0: 0, y0: 0, x1: 100, y1: 100 }),
                    text: null,
                    held: true,
                });
            } else {
                walk(child, local, doc, out);
            }
            continue;
        }
        const value =
            child.tagName === 'text' ? (child.textContent ?? '') : null;
        out.push({
            signature: signatureOf(child),
            label:
                value === null
                    ? `a ${child.tagName} (${child.getAttribute('fill') ?? ''} ${child.getAttribute('stroke') ?? ''})`
                    : `"${value}"`,
            box: mapped(
                local,
                value === null ? shapeBox(child) : textBox(child, value),
            ),
            text: value,
            held: value !== null,
        });
    }
}

export function drawn(svg: string): {
    items: Drawn[];
    width: number;
    height: number;
} {
    const doc = new DOMParser().parseFromString(svg, 'image/svg+xml');
    const root = doc.documentElement;
    const items: Drawn[] = [];
    walk(root, IDENTITY, doc, items);

    return {
        items,
        width: numberOf(root, 'width'),
        height: numberOf(root, 'height'),
    };
}

function overlaps(a: Box, b: Box): boolean {
    return (
        Math.min(a.x1, b.x1) - Math.max(a.x0, b.x0) > SLACK &&
        Math.min(a.y1, b.y1) - Math.max(a.y0, b.y0) > SLACK
    );
}

function holds(outer: Box, inner: Box): boolean {
    return (
        outer.x0 <= inner.x0 + SLACK &&
        outer.y0 <= inner.y0 + SLACK &&
        outer.x1 >= inner.x1 - SLACK &&
        outer.y1 >= inner.y1 - SLACK
    );
}

interface Split {
    before: Drawn[];
    voice: Drawn[];
    rest: Drawn[];
    width: number;
    height: number;
}

function split(bare: string, captioned: string): Split | null {
    const before = drawn(bare).items;
    const { items: after, width, height } = drawn(captioned);
    let prefix = 0;
    while (
        prefix < before.length &&
        before[prefix]?.signature === after[prefix]?.signature
    )
        prefix++;
    let suffix = 0;
    while (
        suffix < before.length - prefix &&
        before[before.length - 1 - suffix]?.signature ===
            after[after.length - 1 - suffix]?.signature
    ) {
        suffix++;
    }
    if (prefix + suffix !== before.length) return null;

    return {
        before,
        voice: after.slice(prefix, after.length - suffix),
        rest: [
            ...after.slice(0, prefix),
            ...after.slice(after.length - suffix),
        ],
        width,
        height,
    };
}

export interface Clearance {
    gap: number;
    label: string;
}

/** The caption block's nearest neighbours above and below it, and the room it leaves each. */
export function captionClearance(
    bare: string,
    captioned: string,
): { above: Clearance; below: Clearance } {
    const parts = split(bare, captioned);
    if (parts === null)
        throw new Error(
            'the caption changed more of the print than its own line',
        );
    const block = boxOf(
        parts.voice.flatMap(({ box }): Array<[number, number]> => [
            [box.x0, box.y0],
            [box.x1, box.y1],
        ]),
    );
    const middle = (block.y0 + block.y1) / 2;
    let above: Clearance = { gap: Infinity, label: 'nothing' };
    let below: Clearance = { gap: Infinity, label: 'nothing' };
    for (const item of parts.rest) {
        const { box } = item;
        if (holds(box, block)) continue;
        if (Math.min(box.x1, block.x1) - Math.max(box.x0, block.x0) <= SLACK)
            continue;
        if ((box.y0 + box.y1) / 2 < middle) {
            if (block.y0 - box.y1 < above.gap)
                above = { gap: block.y0 - box.y1, label: item.label };
        } else if (box.y0 - block.y1 < below.gap) {
            below = { gap: box.y0 - block.y1, label: item.label };
        }
    }

    return { above, below };
}

/** The caption text a print sets, row by row joined back into one line. */
export function printedCaption(bare: string, captioned: string): string {
    return (split(bare, captioned)?.voice ?? [])
        .map((item) => item.text)
        .filter((value) => value !== null)
        .join(' ');
}

/** What a caption broke on a print, judged against the same print without it. */
export function captionFaults(
    bare: string,
    captioned: string,
    story: boolean,
): string[] {
    const parts = split(bare, captioned);
    if (parts === null) {
        return ['the caption changed more of the print than its own line'];
    }
    const { before, voice, rest, width, height } = parts;
    const faults: string[] = [];
    if (/ (?:width|height)="-/.test(captioned)) {
        faults.push('a box is drawn with a negative size');
    }

    const card = { x0: 0, y0: 0, x1: width, y1: height };
    const safe = {
        x0: 0,
        y0: story ? SAFE_TOP : 0,
        x1: width,
        y1: story ? SAFE_BOTTOM : height,
    };
    for (const item of voice) {
        if (!holds(card, item.box))
            faults.push(`caption ${item.label} runs off the card`);
        if (!holds(safe, item.box))
            faults.push(`caption ${item.label} leaves the safe area`);
        for (const other of rest) {
            if (overlaps(item.box, other.box) && !holds(other.box, item.box)) {
                faults.push(`caption ${item.label} overlaps ${other.label}`);
            }
        }
    }

    rest.forEach((item, i) => {
        const was = before[i];
        if (was === undefined) return;
        if (holds(card, was.box) && !holds(card, item.box))
            faults.push(`${item.label} is pushed off the card`);
        if (holds(safe, was.box) && !holds(safe, item.box))
            faults.push(`${item.label} is pushed out of the safe area`);
        rest.forEach((other, j) => {
            const wasOther = before[j];
            if (j <= i || wasOther === undefined) return;
            if (
                overlaps(item.box, other.box) &&
                !overlaps(was.box, wasOther.box)
            ) {
                faults.push(`${item.label} now overlaps ${other.label}`);
            }
            if (
                other.held &&
                holds(was.box, wasOther.box) &&
                !holds(item.box, other.box)
            ) {
                faults.push(
                    `${other.label} no longer fits inside ${item.label}`,
                );
            }
            if (
                item.held &&
                holds(wasOther.box, was.box) &&
                !holds(other.box, item.box)
            ) {
                faults.push(
                    `${item.label} no longer fits inside ${other.label}`,
                );
            }
        });
    });

    return [...new Set(faults)];
}
