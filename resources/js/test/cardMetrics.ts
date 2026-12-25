import { vi } from 'vitest';

import { resetMeasureContext } from '@/lib/card/svg';

/** Plus Jakarta Sans 800 advances per glyph at font-size 1, the widest weight a print sets, read with `measureText` in Chromium. */
const ADVANCES: Record<string, number> = {
    ' ': 0.18,
    '!': 0.4,
    '"': 0.532,
    '#': 0.956,
    $: 0.647,
    '%': 1.07,
    '&': 0.813,
    "'": 0.333,
    '(': 0.407,
    ')': 0.407,
    '*': 0.56,
    '+': 0.678,
    ',': 0.386,
    '-': 0.634,
    '.': 0.408,
    '/': 0.532,
    ':': 0.408,
    ';': 0.428,
    '<': 0.678,
    '=': 0.678,
    '>': 0.678,
    '?': 0.611,
    '@': 0.926,
    A: 0.732,
    B: 0.69,
    C: 0.772,
    D: 0.739,
    E: 0.589,
    F: 0.587,
    G: 0.804,
    H: 0.732,
    I: 0.287,
    J: 0.396,
    K: 0.687,
    L: 0.547,
    M: 0.912,
    N: 0.742,
    O: 0.878,
    P: 0.649,
    Q: 0.878,
    R: 0.667,
    S: 0.647,
    T: 0.552,
    U: 0.724,
    V: 0.712,
    W: 1.032,
    X: 0.682,
    Y: 0.672,
    Z: 0.567,
    '[': 0.449,
    '\\': 0.532,
    ']': 0.449,
    '^': 0.678,
    _: 0.684,
    '`': 0.391,
    a: 0.583,
    b: 0.673,
    c: 0.611,
    d: 0.673,
    e: 0.611,
    f: 0.41,
    g: 0.648,
    h: 0.599,
    i: 0.26,
    j: 0.26,
    k: 0.586,
    l: 0.26,
    m: 0.929,
    n: 0.599,
    o: 0.651,
    p: 0.673,
    q: 0.673,
    r: 0.386,
    s: 0.515,
    t: 0.421,
    u: 0.599,
    v: 0.582,
    w: 0.912,
    x: 0.582,
    y: 0.602,
    z: 0.492,
    '{': 0.425,
    '|': 0.426,
    '}': 0.425,
    '~': 0.678,
    '·': 0.408,
    '×': 0.678,
    '’': 0.386,
    '”': 0.606,
    '“': 0.606,
    '—': 1.014,
    '–': 0.684,
    '°': 0.552,
    é: 0.611,
};

const WIDEST = Math.max(...Object.values(ADVANCES));

/** The browser's text metrics in place of jsdom's missing ones. */
export function stubBrowserTextMetrics(): void {
    let px = 0;
    const context = {
        set font(value: string) {
            px = Number(/([\d.]+)px/.exec(value)?.[1]);
        },
        measureText: (value: string) => ({
            width:
                [...value].reduce(
                    (sum, glyph) => sum + (ADVANCES[glyph] ?? WIDEST),
                    0,
                ) * px,
        }),
    };
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(
        context as unknown as CanvasRenderingContext2D,
    );
    resetMeasureContext();
}
