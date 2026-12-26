import { afterEach, describe, expect, it, vi } from 'vitest';

import { MARK_ARCS } from '@/components/TemariMark';
import {
    cardDoc,
    circle,
    closedLoop,
    doc,
    DIGIT_ADVANCE,
    escape,
    fitRows,
    fitSize,
    group,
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

    it('exports a card 1080 wide, as tall as it is asked to be', () => {
        const card = cardDoc(1620, '<g/>');

        expect(card.height).toBe(1620);
        expect(card.svg).toContain(
            'width="1080" height="1620" viewBox="0 0 1080 1620"',
        );
    });

    it('cuts every card to one corner, with its own defs and cuts beside it', () => {
        const corner =
            '<rect x="0" y="0" width="1080" height="1620" rx="88" fill="#fff"/>';

        const plain = cardDoc(1620, '<path/>').svg;
        expect(plain).toContain(
            `<defs><mask id="card">${corner}</mask></defs>`,
        );
        expect(plain).toContain('<g mask="url(#card)"><path/></g>');
        expect(
            cardDoc(1620, '', { defs: '<clipPath/>', cut: '<circle/>' }).svg,
        ).toContain(
            `<defs><mask id="card">${corner}<circle/></mask><clipPath/></defs>`,
        );
    });

    it("draws TemariMark's own arcs in the one ink it is given", () => {
        const svg = mark(10, 20, 50, '#16181b');

        expect(svg).toContain(`d="${MARK_ARCS.outer}"`);
        expect(svg).toContain(`d="${MARK_ARCS.inner}"`);
        expect(svg.match(/stroke="[^"]+"/g)).toEqual(['stroke="#16181b"']);
        expect(svg).toContain('transform="translate(10 20) scale(0.5)"');
    });

    it('locks the mark up with the wordmark, its ink starting at x', () => {
        const { svg, width } = lockup(100, 200, 50, '#16181b');

        expect(svg).toContain(MARK_ARCS.inner);
        expect(svg).toContain('translate(96.5 175)');
        expect(svg).toContain('>temari<');
        expect(width).toBeGreaterThan(50);
        expect(lockup(400, 80, 50, '#16181b').width).toBeCloseTo(width, 5);
    });

    it('asks for tabular figures on every document', () => {
        const tabular = 'font-variant-numeric:tabular-nums';

        expect(doc(1, 1, '')).toContain(tabular);
        expect(cardDoc(1, '').svg).toContain(tabular);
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
        expect(measure('ABCD', 100, { tracking: 0.05 })).toBeCloseTo(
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

    it('counts every digit at the tabular advance and measures the rest', () => {
        const measured: string[] = [];
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
            measureText: (value: string) => {
                measured.push(value);

                return { width: value.length * 300 };
            },
        } as never);
        resetMeasureContext();

        expect(measure('11:47', 100)).toBeCloseTo(
            (4 * DIGIT_ADVANCE + 0.3) * 100,
            5,
        );
        expect(measured).toEqual([':']);
    });

    it('sets a label on one row while it fits, then on as many as it may take', () => {
        const label = 'one two three four five six';

        expect(fitRows(label, 10, 5000, 2)).toEqual({
            rows: [label],
            size: 10,
        });

        const { rows, size } = fitRows(label, 10, 90, 2);
        expect(rows).toHaveLength(2);
        expect(rows.join(' ')).toBe(label);
        for (const row of rows) {
            expect(measure(row, size)).toBeLessThanOrEqual(90);
        }

        const only = fitRows(label, 10, 90, 1);
        expect(only.rows).toEqual([label]);
        expect(measure(label, only.size)).toBeCloseTo(90, 5);
    });

    it('shrinks a word too long for the room rather than cutting it', () => {
        const { rows, size } = fitRows('unbreakable', 20, 40, 2);

        expect(rows).toEqual(['unbreakable']);
        expect(measure('unbreakable', size)).toBeLessThanOrEqual(40);
    });
});

describe('word wrap', () => {
    it('wraps on whole words to the measured width', () => {
        const rows = wrap('one two three four five six', 10, 60);

        expect(rows.join(' ')).toBe('one two three four five six');
        for (const row of rows) {
            expect(measure(row, 10)).toBeLessThanOrEqual(60);
        }
        expect(wrap('unbreakable', 10, 5)).toEqual(['unbreakable']);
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

    it('seeds a map off its serial', () => {
        expect(serialSeed('TMR-0418')).toBe(serialSeed('TMR-0418'));
        expect(serialSeed('TMR-0418')).not.toBe(serialSeed('TMR-0419'));
        expect(serialSeed('TMR-0418')).toBeLessThan(997);
    });
});
