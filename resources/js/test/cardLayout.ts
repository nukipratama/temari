import { MARK_ARCS } from '@/components/TemariMark';
import { measure } from '@/lib/card/svg';

interface Box {
    x0: number;
    y0: number;
    x1: number;
    y1: number;
}

interface Drawn {
    label: string;
    box: Box;
}

type Matrix = [number, number, number, number, number, number];

const IDENTITY: Matrix = [1, 0, 0, 1, 0, 0];
const SLACK = 0.5;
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
        weight: numberOf(element, 'font-weight'),
        tracking: numberOf(element, 'letter-spacing') / size,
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
    const shapes = [...group.querySelectorAll(':not(g)')].map((shape) =>
        shape.getAttribute('d'),
    );

    return (
        shapes.length > 0 &&
        shapes.every((d) => d === MARK_ARCS.outer || d === MARK_ARCS.inner)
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
                    label: `the ${clip} clip`,
                    box: mapped(local, shapeBox(clipRect)),
                });
            } else if (isMark(child)) {
                out.push({
                    label: 'a mark',
                    box: mapped(local, { x0: 0, y0: 0, x1: 100, y1: 100 }),
                });
            } else {
                walk(child, local, doc, out);
            }
            continue;
        }
        const value =
            child.tagName === 'text' ? (child.textContent ?? '') : null;
        out.push({
            label:
                value === null
                    ? `a ${child.tagName} (${child.getAttribute('fill') ?? ''} ${child.getAttribute('stroke') ?? ''})`
                    : `"${value}"`,
            box: mapped(
                local,
                value === null ? shapeBox(child) : textBox(child, value),
            ),
        });
    }
}

function drawn(svg: string): {
    items: Drawn[];
    box: Box;
} {
    const doc = new DOMParser().parseFromString(svg, 'image/svg+xml');
    const root = doc.documentElement;
    const items: Drawn[] = [];
    walk(root, IDENTITY, doc, items);
    const [x = 0, y = 0, width = 0, height = 0] = (
        root.getAttribute('viewBox') ?? ''
    )
        .split(/\s+/)
        .map(Number);

    return { items, box: { x0: x, y0: y, x1: x + width, y1: y + height } };
}

function holds(outer: Box, inner: Box): boolean {
    return (
        outer.x0 <= inner.x0 + SLACK &&
        outer.y0 <= inner.y0 + SLACK &&
        outer.x1 >= inner.x1 - SLACK &&
        outer.y1 >= inner.y1 - SLACK
    );
}

/** Everything a print draws that runs past the edge of its own view box, so the export would clip it. */
export function offCard(svg: string): string[] {
    const { items, box } = drawn(svg);

    return items
        .filter((item) => !holds(box, item.box))
        .map((item) => item.label);
}

function crosses(a: Box, b: Box): boolean {
    return (
        a.x0 < b.x1 - SLACK &&
        b.x0 < a.x1 - SLACK &&
        a.y0 < b.y1 - SLACK &&
        b.y0 < a.y1 - SLACK
    );
}

/** Every pair of texts a print sets one over the other. */
export function overlaps(svg: string): string[] {
    const texts = drawn(svg).items.filter((item) => item.label.startsWith('"'));

    return texts.flatMap((a, i) =>
        texts
            .slice(i + 1)
            .filter((b) => crosses(a.box, b.box))
            .map((b) => `${a.label} over ${b.label}`),
    );
}
