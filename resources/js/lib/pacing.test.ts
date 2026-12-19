import { describe, expect, it } from 'vitest';

import type { PlannedSplit } from '@/types/inertia';

import { TEN_K_PACING } from '@/components/catalogue/fixtures';
import {
    directionLabel,
    evenPace,
    halves,
    halvesLabel,
    PACING_POSITIONS,
    pacingValueText,
    speedShare,
    splitEndLabel,
    spreadLabel,
} from '@/lib/pacing';
import { defined } from '@/test/defined';

function split(km: number, distance: number, time: number): PlannedSplit {
    return {
        km,
        distance_m: distance,
        time_sec: time,
        pace_sec_per_km: Math.round((time * 1000) / distance),
        pace_range: { fast_sec_per_km: 0, slow_sec_per_km: 0 },
    };
}

describe('pacing', () => {
    it('runs thirteen positions from -6 to 6', () => {
        expect(PACING_POSITIONS).toEqual([
            -6, -5, -4, -3, -2, -1, 0, 1, 2, 3, 4, 5, 6,
        ]);
    });

    it('labels a position with its spread and direction', () => {
        expect(spreadLabel(-1)).toBe('−0.5%');
        expect(spreadLabel(0)).toBe('even');
        expect(spreadLabel(3)).toBe('+1.5%');
        expect(spreadLabel(-6)).toBe('−3%');
        expect(directionLabel(-2)).toBe('start slower');
        expect(directionLabel(0)).toBe('even');
        expect(directionLabel(2)).toBe('start faster');
        expect(pacingValueText(-1)).toBe('start slower, −0.5%');
        expect(pacingValueText(0)).toBe('even');
        expect(pacingValueText(4)).toBe('start faster, +2%');
    });

    it("splits a 61:00 10K at −3% into the ADR's halves", () => {
        const splits = TEN_K_PACING['-6'] ?? [];

        expect(halves(splits)).toEqual([1857, 1803]);
        expect(halvesLabel(splits)).toBe('30:57 / 30:03');
    });

    it('shares the km that crosses halfway pro rata, and writes long halves as H:MM:SS', () => {
        const splits = [
            split(1, 1000, 6000),
            split(2, 1000, 6000),
            split(3, 500, 3200),
        ];

        expect(halves(splits)).toEqual([7500, 7700]);
        expect(halvesLabel(splits)).toBe('2:05:00 / 2:08:20');
        expect(halves([])).toEqual([0, 0]);
    });

    it('labels a whole km by its number and an odd last km by the distance run', () => {
        const splits = [
            split(1, 1000, 300),
            split(2, 1000, 300),
            split(3, 97, 30),
        ];

        expect(splitEndLabel(defined(splits[1]), splits)).toBe('2');
        expect(splitEndLabel(defined(splits[2]), splits)).toBe('2.1');
    });

    it('places a pace on the slider reach, faster reading higher', () => {
        const even = evenPace(TEN_K_PACING['0'] ?? []);

        expect(even).toBe(366);
        expect(speedShare(even, even)).toBeCloseTo(0.5);
        expect(speedShare(even * 1.03, even)).toBeCloseTo(0);
        expect(speedShare(even * 0.97, even)).toBeCloseTo(1);
        expect(speedShare(even * 1.2, even)).toBe(0);
        expect(speedShare(even * 0.8, even)).toBe(1);
        expect(evenPace([])).toBe(0);
        expect(speedShare(300, 0)).toBe(0.5);
    });
});
