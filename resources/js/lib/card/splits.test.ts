import { describe, expect, it } from 'vitest';

import type { SplitsPayload } from '@/lib/card/types';

import {
    averageStrength,
    bars,
    chunkKm,
    formatDuration,
    formatLength,
    isWrapped,
    MIN_STRENGTH,
    printedRows,
    RECOVERY_STRENGTH,
    rowPace,
    rowSize,
    sessionName,
    stickerColumns,
    strengthOf,
} from '@/lib/card/splits';
import { SPLIT_RUNS } from '@/test/splitRuns';

const km = (seconds: number[]): SplitsPayload => ({
    mode: 'splits',
    segments: seconds.map((each) => ({
        kind: 'km',
        metres: 1000,
        seconds: each,
    })),
});

describe('splits maths', () => {
    it('scales speed honestly from 0.6 to 1 of the fastest bar', () => {
        expect(strengthOf(10, 10)).toBe(1);
        expect(strengthOf(6, 10)).toBe(MIN_STRENGTH);
        expect(strengthOf(3, 10)).toBe(MIN_STRENGTH);
        expect(strengthOf(8, 10)).toBeCloseTo(
            MIN_STRENGTH + 0.5 * (1 - MIN_STRENGTH),
        );
        expect(strengthOf(12, 10)).toBe(1);
        expect(strengthOf(5, 0)).toBe(MIN_STRENGTH);
    });

    it('keeps a flat run looking flat', () => {
        const strengths = bars(SPLIT_RUNS.easy).map((bar) => bar.strength);

        expect(Math.min(...strengths)).toBeGreaterThan(0.85);
    });

    it('lights the fastest full km, never the partial km', () => {
        const run: SplitsPayload = {
            mode: 'splits',
            segments: [
                { kind: 'km', metres: 1000, seconds: 300 },
                { kind: 'km', metres: 1000, seconds: 290 },
                { kind: 'partial', metres: 400, seconds: 100 },
            ],
        };

        expect(bars(run).map((bar) => bar.fastest)).toEqual([
            false,
            true,
            false,
        ]);
        expect(bars(run)[2]?.strength).toBe(1);
    });

    it('lights only a work rep in reps mode, and draws recoveries thin and low', () => {
        const list = bars(SPLIT_RUNS.eight);
        const fastest = list.filter((bar) => bar.fastest);

        expect(fastest).toHaveLength(1);
        expect(fastest[0]?.kind).toBe('rep');
        expect(fastest[0]?.seconds).toBeCloseTo(0.8 * 241);
        expect(
            list
                .filter((bar) => bar.kind === 'recovery')
                .every((bar) => bar.strength === RECOVERY_STRENGTH),
        ).toBe(true);
    });

    it('lets a fast warm-up neither win nor lose the reps their fastest', () => {
        const run: SplitsPayload = {
            mode: 'reps',
            segments: [
                { kind: 'warmup', metres: 1000, seconds: 200 },
                { kind: 'rep', metres: 400, seconds: 100 },
                { kind: 'cooldown', metres: 1000, seconds: 200 },
            ],
        };

        expect(bars(run).map((bar) => bar.fastest)).toEqual([
            false,
            true,
            false,
        ]);
        expect(printedRows(run).map((row) => row.fastest)).toEqual([
            false,
            true,
            false,
        ]);
    });

    it('prints every km and the partial km on a run of ten km or less', () => {
        const rows = printedRows(SPLIT_RUNS.easy);

        expect(rows.map((row) => row.label)).toEqual([
            '1',
            '2',
            '3',
            '4',
            '5',
            '6',
            '6.4',
        ]);
        expect(rows.map((row) => row.kind)).toEqual([
            'km',
            'km',
            'km',
            'km',
            'km',
            'km',
            'partial',
        ]);
        expect(rows.find((row) => row.fastest)?.label).toBe('1');
        expect(rowPace(rows[6]!)).toBe('6:20');
    });

    it('merges a run over ten full km into whole-km chunks, the partial km apart', () => {
        const rows = printedRows(SPLIT_RUNS.long);

        expect(rows.map((row) => row.label)).toEqual([
            '3',
            '6',
            '9',
            '12',
            '15',
            '18',
            '21',
            '21.1',
        ]);
        expect(
            rows
                .slice(0, 7)
                .every((row) => row.kind === 'chunk' && row.metres === 3000),
        ).toBe(true);
        expect(rows[0]).toMatchObject({
            from: 0,
            to: 2,
            seconds: 345 + 343 + 344,
        });
        expect(rows[6]).toMatchObject({ from: 18, to: 20, fastest: true });
        expect(rows[7]).toMatchObject({
            kind: 'partial',
            from: 21,
            to: 21,
            fastest: false,
        });
        expect(rowPace(rows[0]!)).toBe('5:44');
    });

    it('sizes a chunk to print at most ten, the last chunk taking what is left', () => {
        expect(chunkKm(10)).toBe(1);
        expect(chunkKm(11)).toBe(2);
        expect(chunkKm(21)).toBe(3);
        expect(chunkKm(42)).toBe(5);

        const rows = printedRows(km(Array.from({ length: 23 }, () => 300)));

        expect(rows.map((row) => row.label)).toEqual([
            '3',
            '6',
            '9',
            '12',
            '15',
            '18',
            '21',
            '23',
        ]);
        expect(rows.at(-1)).toMatchObject({ metres: 2000, from: 21, to: 22 });
    });

    it('prints each rep with its length and pace, warm-up and cool-down beside them, recoveries never', () => {
        const rows = printedRows(SPLIT_RUNS.eight);

        expect(rows.map((row) => row.label)).toEqual([
            'warm-up',
            '1',
            '2',
            '3',
            '4',
            '5',
            '6',
            'cool-down',
        ]);
        expect([rowSize(rows[1]!), rowPace(rows[1]!)]).toEqual([
            '800 m',
            '4:07',
        ]);
        expect([rowSize(rows[0]!), rowPace(rows[0]!)]).toEqual([
            '2.0 km',
            '5:55',
        ]);
        expect(rows.find((row) => row.fastest)?.label).toBe('6');
    });

    it('wraps the rows into two columns above ten reps', () => {
        expect(isWrapped(SPLIT_RUNS.eight)).toBe(false);
        expect(isWrapped(SPLIT_RUNS.four)).toBe(true);
        expect(isWrapped(SPLIT_RUNS.long)).toBe(false);
    });

    it('names a session whose reps share a length', () => {
        expect(sessionName(SPLIT_RUNS.eight)).toBe('6 × 800 m');
        expect(sessionName(SPLIT_RUNS.four)).toBe('12 × 400 m');
        expect(sessionName(SPLIT_RUNS.easy)).toBeNull();
        expect(
            sessionName({
                mode: 'reps',
                segments: [
                    { kind: 'rep', metres: 400, seconds: 90 },
                    { kind: 'rep', metres: 800, seconds: 190 },
                ],
            }),
        ).toBeNull();
        expect(sessionName({ mode: 'reps', segments: [] })).toBeNull();
    });

    it('names a timed session by its rep time, and drops the count when the times differ', () => {
        expect(sessionName(SPLIT_RUNS.timed)).toBe('4 × 4 min');
        expect(sessionName(SPLIT_RUNS.timePyramid)).toBeNull();
        expect(formatDuration(241)).toBe('4 min');
        expect(formatDuration(88)).toBe('90 s');
        expect(formatDuration(30)).toBe('30 s');
        expect(formatDuration(45)).toBe('45 s');
        expect(formatDuration(77)).toBe('77 s');
        expect(formatDuration(115)).toBe('115 s');
        expect(formatDuration(150)).toBe('2:30');
        expect(formatDuration(197)).toBe('3:17');
        expect(rowSize(printedRows(SPLIT_RUNS.timed)[1]!)).toBe('4 min');
    });

    it('sets a sticker in three columns above twenty reps', () => {
        expect(stickerColumns(SPLIT_RUNS.eight)).toBe(1);
        expect(stickerColumns(SPLIT_RUNS.four)).toBe(2);
        expect(stickerColumns(SPLIT_RUNS.many)).toBe(3);
        expect(stickerColumns(SPLIT_RUNS.long)).toBe(1);
    });

    it('rounds a rep length to the nearest 100 m within 5% of it, and prints whole metres otherwise', () => {
        expect(formatLength(803)).toBe('800 m');
        expect(formatLength(797)).toBe('800 m');
        expect(formatLength(381)).toBe('400 m');
        expect(formatLength(250)).toBe('250 m');
        expect(formatLength(437)).toBe('437 m');
        expect(
            sessionName({
                mode: 'reps',
                segments: [
                    { kind: 'rep', metres: 803, seconds: 196 },
                    { kind: 'rep', metres: 797, seconds: 195 },
                ],
            }),
        ).toBe('2 × 800 m');
    });

    it('scales the run average on the same honest scale as its bars', () => {
        const run: SplitsPayload = {
            mode: 'splits',
            segments: [
                { kind: 'km', metres: 1000, seconds: 300 },
                { kind: 'km', metres: 1000, seconds: 400 },
            ],
        };

        expect(averageStrength(run)).toBeCloseTo(
            strengthOf(2000 / 700, 1000 / 300),
        );
        expect(averageStrength({ mode: 'splits', segments: [] })).toBe(
            MIN_STRENGTH,
        );
    });

    it('prints a length in metres below a km and in km above it', () => {
        expect(formatLength(800)).toBe('800 m');
        expect(formatLength(1500)).toBe('1.5 km');
    });

    it('draws nothing from no segments', () => {
        const empty: SplitsPayload = { mode: 'splits', segments: [] };

        expect(bars(empty)).toEqual([]);
        expect(printedRows(empty)).toEqual([]);
    });
});
