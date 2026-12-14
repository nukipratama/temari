import { afterEach, describe, expect, it, vi } from 'vitest';

import { MARK_ARCS } from '@/components/TemariMark';
import { DISPLAY, HORIZON } from '@/lib/card/palette';
import {
    circle,
    closedLoop,
    doc,
    escape,
    filledCells,
    fitSize,
    group,
    joinWithin,
    line,
    lockup,
    mark,
    measure,
    num,
    path,
    polylinePath,
    rect,
    resetMeasureContext,
    serialSeed,
    text,
    truncate,
    fittedCaption,
    voiceLine,
    wrap,
} from '@/lib/card/svg';

describe('svg primitives', () => {
    it('draws nothing for a label with nothing to say', () => {
        expect(text('', 0, 0, 20, '#000')).toBe('');
        expect(text('   ', 0, 0, 20, '#000')).toBe('');
        expect(text('5.28', 0, 0, 20, '#000')).toContain('>5.28<');
    });

    it('escapes what it sets, so a run name cannot break the document', () => {
        expect(escape('a & <b> "c"')).toBe('a &amp; &lt;b&gt; &quot;c&quot;');
        expect(text('a & b', 0, 0, 20, '#000')).toContain('a &amp; b');
    });

    it('sets a font variation as inline style, and none when it has none', () => {
        expect(
            text('a', 0, 0, 20, '#000', { variation: "'WONK' 0" }),
        ).toContain(`style="font-variation-settings:'WONK' 0"`);
        expect(text('a', 0, 0, 20, '#000')).not.toContain('style=');
    });

    it('omits an attribute it was given nothing for', () => {
        const plain = rect(0, 0, 10, 10);
        expect(plain).not.toContain('stroke=');
        expect(plain).toContain('fill="none"');
        expect(
            rect(0, 0, 10, 10, { stroke: '#000', strokeWidth: 2, radius: 4 }),
        ).toContain('rx="4"');
    });

    it('rounds coordinates down to two decimals to keep the file small', () => {
        expect(num(12.3456)).toBe('12.35');
        expect(num(12)).toBe('12');
        expect(num(12.5)).toBe('12.5');
    });

    it('wraps a document at the exact pixel size, with defs only when given', () => {
        expect(doc(1080, 1920, '<g/>')).toContain(
            'width="1080" height="1920" viewBox="0 0 1080 1920"',
        );
        expect(doc(1, 1, '', '<filter/>')).toContain('<defs><filter/></defs>');
        expect(doc(1, 1, '')).not.toContain('<defs>');
    });

    it("draws TemariMark's own arcs, the outer on horizon and the inner in the ink it is given", () => {
        const svg = mark(10, 20, 50, '#16181b');

        expect(svg).toContain(`stroke="${HORIZON}" d="${MARK_ARCS.outer}"`);
        expect(svg).toContain(`stroke="#16181b" d="${MARK_ARCS.inner}"`);
        expect(svg).toContain('transform="translate(10 20) scale(0.5)"');
    });

    it('locks the mark up with the mono wordmark, as on Login', () => {
        const start = lockup(100, 200, 56, '#16181b');
        const end = lockup(900, 200, 56, '#16181b', 'end');

        expect(start.svg).toContain(MARK_ARCS.inner);
        expect(start.svg).toContain(
            'font-family="JetBrains Mono" font-size="39.76" font-weight="700"',
        );
        expect(start.svg).toContain('>temari<');
        expect(end.width).toBeCloseTo(start.width, 5);
        expect(end.svg).toContain(
            `translate(${num(900 - end.width)} ${num(200 - 28)})`,
        );
    });

    it('emits the other primitives with their own geometry', () => {
        expect(line(0, 0, 10, 0, '#000', { dash: '2 2' })).toContain(
            'stroke-dasharray="2 2"',
        );
        expect(circle(1, 2, 3, { fill: '#fff' })).toContain('r="3"');
        expect(path('M0,0L1,1', { stroke: '#000' })).toContain('d="M0,0L1,1"');
        expect(group('<g/>', { clip: 'url(#x)' })).toContain('clip-path');
        expect(group('<g/>')).toBe('<g><g/></g>');
    });
});

describe('measurement', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        resetMeasureContext();
    });

    it('scales linearly with the size and adds the tracking per glyph', () => {
        const single = measure('ABCD', 100);
        expect(measure('ABCD', 200)).toBeCloseTo(single * 2, 5);
        expect(measure('ABCD', 100, { tracking: 5 })).toBeCloseTo(
            single + 20,
            5,
        );
    });

    it('fits a figure to the room it has instead of stepping a fixed ladder', () => {
        const wide = fitSize('1:52:30', 400, 200);
        const narrow = fitSize('18.40', 400, 200);

        expect(wide).toBeLessThan(narrow);
        expect(measure('1:52:30', wide)).toBeCloseTo(200, 5);
        // Never grows past the nominal size just because there is room.
        expect(fitSize('5', 120, 5000)).toBe(120);
        expect(fitSize('', 120, 500)).toBe(120);
    });

    it('clips a label to a width budget rather than a character count', () => {
        const long = 'JAKARTA SELATAN, DAERAH KHUSUS IBUKOTA';
        const clipped = truncate(long, 20, 200);

        expect(clipped.length).toBeLessThan(long.length);
        expect(measure(clipped, 20)).toBeLessThanOrEqual(200);
        expect(truncate('SHORT', 20, 500)).toBe('SHORT');
        expect(truncate('SHORT', 900, 1)).toBe('');
    });

    it('measures a face below its optical maximum at the size it is set, not scaled down from 1000px', () => {
        const metrics = vi.fn((value: string) => ({ width: value.length }));
        let px = 0;
        const fake = {
            set font(value: string) {
                px = Number(/(\d+)px/.exec(value)?.[1]);
            },
            measureText: (value: string) => ({
                width: metrics(value).width * px * (px < 144 ? 0.7 : 0.5),
            }),
        };
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(
            fake as unknown as CanvasRenderingContext2D,
        );
        resetMeasureContext();

        const font = { family: DISPLAY, weight: 600, italic: true };
        expect(measure('optical', 46, font)).toBeCloseTo(7 * 0.7 * 46, 5);
        expect(measure('optical', 300, font)).toBeCloseTo(7 * 0.5 * 300, 5);
    });

    it('joins as many parts as fit and never splits one', () => {
        const parts = ['HEAT TAMER', 'SPEEDSTER', 'NIGHT OWL'];
        const joined = joinWithin(parts, '  ·  ', 20, 260);

        expect(joined).toBe('HEAT TAMER');
        expect(joinWithin(parts, '  ·  ', 20, 10)).toBe('');
        expect(joinWithin(parts, '  ·  ', 20, 5000)).toContain('NIGHT OWL');
    });
});

describe('voice line', () => {
    it('wraps on whole words to the measured width', () => {
        const rows = wrap('one two three four five six', 10, 60);

        expect(rows.join(' ')).toBe('one two three four five six');
        for (const row of rows) {
            expect(measure(row, 10)).toBeLessThanOrEqual(60);
        }
        expect(wrap('unbreakable', 10, 5)).toEqual(['unbreakable']);
    });

    it('sets the sentence in Fraunces beside the mark and steps down to three rows', () => {
        const sentence =
            'Hold the Line did exactly what it said it would, the last three kilometres came in faster than the first three.';
        const roomy = voiceLine('A short line.', 0, 0, 900, '#16181b', 40);
        const tight = voiceLine(sentence, 0, 0, 900, '#16181b', 40);

        expect(roomy.svg).toContain(MARK_ARCS.outer);
        expect(roomy.svg).toContain('font-family="Fraunces"');
        expect(roomy.height).toBeCloseTo(40 * 1.18, 5);
        expect(tight.svg.match(/<text /g)).toHaveLength(3);
        expect(tight.height).toBeLessThan(3 * 40 * 1.18);
        expect(
            voiceLine('A short line.', 0, 0, 900, '#16181b', 40, false).svg,
        ).not.toContain(MARK_ARCS.outer);
    });

    it.each([40, 46])(
        'steps a line too long for three rows down from %d no further than 0.85 of its size, then gives it more rows',
        (nominal) => {
            const caption =
                'Twelve 400s at 3:45 with a 90-second jog between, after a 2 km warm-up. Steady through the first eight, a little quicker over the last four, and the final rep came in quickest of the session.';
            const block = voiceLine(caption, 0, 0, 900, '#16181b', nominal);
            const sizes = [...block.svg.matchAll(/font-size="([\d.]+)"/g)].map(
                (match) => Number(match[1]),
            );

            expect(sizes.length).toBeGreaterThan(3);
            expect(Math.min(...sizes)).toBeGreaterThanOrEqual(nominal * 0.85);
            expect(block.height).toBeCloseTo(
                sizes.length * (sizes[0] ?? 0) * 1.18,
                5,
            );
        },
    );

    it('keeps the nominal size when a higher row cap already fits the sentence', () => {
        const sentence =
            'Hold the Line did exactly what it said it would, the last three kilometres came in faster than the first three.';
        const block = voiceLine(sentence, 0, 0, 900, '#16181b', 40, true, 6);
        const rows = block.svg.match(/<text /g) ?? [];

        expect(rows.length).toBeGreaterThan(3);
        expect(rows.length).toBeLessThanOrEqual(6);
        expect(block.svg).not.toMatch(/font-size="(?!40")\d+/);
    });
});

describe('fitted caption', () => {
    const caption =
        'Six 800s at 4:05 with a 2-minute jog between. Steady through the set. The last one came in quickest.';
    const within = (limit: number) => (value: string) => value.length <= limit;

    it('keeps the whole caption when it fits', () => {
        expect(fittedCaption(caption, within(500))).toBe(caption);
    });

    it('keeps as many leading whole sentences as fit', () => {
        expect(fittedCaption(caption, within(80))).toBe(
            'Six 800s at 4:05 with a 2-minute jog between. Steady through the set.',
        );
        expect(fittedCaption(caption, within(50))).toBe(
            'Six 800s at 4:05 with a 2-minute jog between.',
        );
    });

    it('cuts a first sentence too long for the room at a word, dropping its trailing comma, with an ellipsis', () => {
        expect(fittedCaption(caption, within(34))).toBe(
            'Six 800s at 4:05 with a 2-minute\u2026',
        );
        expect(fittedCaption('Twelve 400s, then home.', within(14))).toBe(
            'Twelve 400s\u2026',
        );
    });

    it('keeps at least the first word', () => {
        expect(fittedCaption(caption, within(1))).toBe('Six\u2026');
    });
});

describe('geometry', () => {
    it('builds a path out of projected points, open or closed', () => {
        expect(
            polylinePath([
                [0, 0],
                [1, 2],
            ]),
        ).toBe('M0,0L1,2');
        expect(
            polylinePath(
                [
                    [0, 0],
                    [1, 2],
                ],
                true,
            ),
        ).toBe('M0,0L1,2Z');
        expect(polylinePath([])).toBe('');
    });

    it('draws the same landscape for the same seed', () => {
        expect(closedLoop(0, 0, 10, 10, 7)).toBe(closedLoop(0, 0, 10, 10, 7));
        expect(closedLoop(0, 0, 10, 10, 7)).not.toBe(
            closedLoop(0, 0, 10, 10, 8),
        );
    });

    it('seeds a plate off its serial, the same way the server did', () => {
        expect(serialSeed('TMR-0418')).toBe(serialSeed('TMR-0418'));
        expect(serialSeed('TMR-0418')).not.toBe(serialSeed('TMR-0419'));
        expect(serialSeed('TMR-0418')).toBeLessThan(997);
    });

    it('drops a cell it has no value for, so a row never divides by it', () => {
        expect(
            filledCells([
                ['TIME', '32:18'],
                ['AVG HR', ''],
            ]),
        ).toEqual([['TIME', '32:18']]);
    });
});
