import { describe, expect, it } from 'vitest';

import type { StreamSummaryPerKm } from '@/types/inertia';

import {
    FULL_SPREAD_SEC,
    computeBarWidth,
    lapsMatchSplits,
    paceScale,
    paceSecOf,
} from './splits';

function row(overrides: Partial<StreamSummaryPerKm> = {}): StreamSummaryPerKm {
    return { km: 1, pace: '5:30', ...overrides };
}

describe('paceSecOf', () => {
    it('parses an "M:SS" pace into seconds', () => {
        expect(paceSecOf(row({ pace: '5:30' }))).toBe(330);
    });

    it('returns null for a pace with no "M:SS" shape', () => {
        expect(paceSecOf(row({ pace: 'n/a' }))).toBeNull();
    });

    it('returns null when a "M:SS" segment is not numeric', () => {
        expect(paceSecOf(row({ pace: 'x:30' }))).toBeNull();
    });
});

describe('paceScale', () => {
    it('anchors on the fastest and slowest parseable pace', () => {
        expect(
            paceScale([
                row({ pace: '6:00' }),
                row({ pace: '5:30' }),
                row({ pace: '6:20' }),
            ]),
        ).toEqual({ fastest: 330, slowest: 380 });
    });

    it('ignores rows with no parseable pace', () => {
        expect(
            paceScale([row({ pace: 'n/a' }), row({ pace: '5:30' })]),
        ).toEqual({ fastest: 330, slowest: 330 });
    });

    it('reports no scale at all when nothing parses', () => {
        expect(paceScale([row({ pace: 'n/a' })])).toEqual({
            fastest: null,
            slowest: null,
        });
    });

    it('reports no scale for an empty row set', () => {
        expect(paceScale([])).toEqual({ fastest: null, slowest: null });
    });

    it('scales a lap row the same way as a split row', () => {
        expect(
            paceScale([{ pace: '6:00' }, { pace: '5:45' }, { pace: '6:10' }]),
        ).toEqual({ fastest: 345, slowest: 370 });
    });
});

const FASTEST_SEC = 300;
const FASTEST_WIDTH_PCT = 90;
const MAX_SWING_PCT = 50;
const NEUTRAL_WIDTH_PCT = 60;

describe('computeBarWidth', () => {
    it('returns the neutral width when the row pace is unknown', () => {
        expect(computeBarWidth(null, FASTEST_SEC, FASTEST_SEC + 30)).toBe(
            NEUTRAL_WIDTH_PCT,
        );
    });

    it('returns the neutral width when there is no fastest/slowest scale', () => {
        expect(computeBarWidth(FASTEST_SEC, null, FASTEST_SEC + 30)).toBe(
            NEUTRAL_WIDTH_PCT,
        );
        expect(computeBarWidth(FASTEST_SEC, FASTEST_SEC, null)).toBe(
            NEUTRAL_WIDTH_PCT,
        );
    });

    it('returns the neutral width when every split shares one pace (degenerate scale)', () => {
        expect(computeBarWidth(FASTEST_SEC, FASTEST_SEC, FASTEST_SEC)).toBe(
            NEUTRAL_WIDTH_PCT,
        );
    });

    it('anchors the fastest km at the fastest width', () => {
        expect(
            computeBarWidth(
                FASTEST_SEC,
                FASTEST_SEC,
                FASTEST_SEC + FULL_SPREAD_SEC,
            ),
        ).toBe(FASTEST_WIDTH_PCT);
    });

    it('drops the slowest km by the whole swing once the spread reaches FULL_SPREAD_SEC', () => {
        const slowest = FASTEST_SEC + FULL_SPREAD_SEC;
        expect(computeBarWidth(slowest, FASTEST_SEC, slowest)).toBe(
            FASTEST_WIDTH_PCT - MAX_SWING_PCT,
        );
    });

    it('drops a km halfway between the anchors by half the swing', () => {
        const slowest = FASTEST_SEC + FULL_SPREAD_SEC;
        const midpoint = FASTEST_SEC + FULL_SPREAD_SEC / 2;
        expect(computeBarWidth(midpoint, FASTEST_SEC, slowest)).toBe(
            FASTEST_WIDTH_PCT - MAX_SWING_PCT / 2,
        );
    });

    it.each([
        ['slower than the slowest', FASTEST_SEC + 300, FASTEST_SEC + 30],
        ['faster than the fastest', FASTEST_SEC - 60, FASTEST_SEC],
    ])('holds a pace %s km at the end of the band', (_, sec, end) => {
        const slowest = FASTEST_SEC + FULL_SPREAD_SEC;

        expect(computeBarWidth(sec, FASTEST_SEC, slowest)).toBe(
            computeBarWidth(end, FASTEST_SEC, slowest),
        );
    });

    it('scales the swing down proportionally when the spread is under FULL_SPREAD_SEC', () => {
        const tightSpreadSec = 2;
        const slowest = FASTEST_SEC + tightSpreadSec;
        const compressedSwing = Math.round(
            (tightSpreadSec / FULL_SPREAD_SEC) * MAX_SWING_PCT,
        );
        expect(computeBarWidth(slowest, FASTEST_SEC, slowest)).toBe(
            FASTEST_WIDTH_PCT - compressedSwing,
        );
    });
});

describe('lapsMatchSplits', () => {
    const kms = [{ pace: '6:00' }, { pace: '5:50' }];
    const lap = (lapNo: number, distance_m: number, pace: string) => ({
        lap: lapNo,
        distance_m,
        elapsed_sec: 360,
        pace,
    });

    it('matches the watch splitting every km, with or without a short last lap', () => {
        const grid = [lap(1, 1000, '6:00'), lap(2, 998, '5:50')];

        expect(lapsMatchSplits(grid, kms)).toBe(true);
        expect(lapsMatchSplits([...grid, lap(3, 420, '5:40')], kms)).toBe(true);
    });

    it('counts a last lap a few metres short of a km as that km', () => {
        expect(
            lapsMatchSplits([lap(1, 1000, '6:00'), lap(2, 962, '5:50')], kms),
        ).toBe(true);
    });

    it('keeps interval laps, even when they come out as many as the kms', () => {
        expect(
            lapsMatchSplits([lap(1, 800, '6:00'), lap(2, 400, '5:50')], kms),
        ).toBe(false);
        expect(
            lapsMatchSplits([lap(1, 1400, '6:00'), lap(2, 600, '5:50')], kms),
        ).toBe(false);
    });

    it('keeps laps that read a different pace from the split beside them', () => {
        expect(
            lapsMatchSplits([lap(1, 1000, '6:00'), lap(2, 1000, '5:20')], kms),
        ).toBe(false);
    });

    it('keeps laps when a km is missing from either side', () => {
        expect(lapsMatchSplits([lap(1, 1000, '6:00')], kms)).toBe(false);
        expect(
            lapsMatchSplits(
                [
                    lap(1, 1000, '6:00'),
                    lap(2, 1000, '5:50'),
                    lap(3, 1000, '5:40'),
                ],
                kms,
            ),
        ).toBe(false);
    });

    it('matches nothing without laps', () => {
        expect(lapsMatchSplits([], kms)).toBe(false);
    });
});
