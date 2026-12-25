import { describe, expect, it } from 'vitest';

import { paceSecOf } from '@/lib/splits';
import { verdictHeadline, verdictScore } from '@/lib/verdict';

import {
    DEMO_TODAY,
    DEMO_TREND,
    DEMO_WEEK,
    EASY_MATCH,
    EASY_PAIR,
    EASY_SPLITS,
    TEMPO_PAIR,
} from './demoRuns';

const daysBetween = (from: string, to: string) =>
    (Date.parse(to) - Date.parse(from)) / 86_400_000;

const EASY_BAND = { fastest: 391, slowest: 450 };

describe('demoRuns', () => {
    it.each([EASY_PAIR, TEMPO_PAIR])(
        'pairs runs the matcher would pair ($daysAgo days apart)',
        ({ now, past, daysAgo }) => {
            expect(daysBetween(past.date, now.date)).toBe(daysAgo);
            expect(daysAgo).toBeGreaterThanOrEqual(21);
            expect(daysAgo).toBeLessThanOrEqual(365);
            expect(Math.abs(past.km - now.km)).toBeLessThanOrEqual(0.5);
        },
    );

    it('keeps each pair inside one pace band', () => {
        [EASY_PAIR.now, EASY_PAIR.past].forEach(({ paceSec }) => {
            expect(paceSec).toBeGreaterThanOrEqual(EASY_BAND.fastest);
            expect(paceSec).toBeLessThanOrEqual(EASY_BAND.slowest);
        });
        [TEMPO_PAIR.now, TEMPO_PAIR.past].forEach(({ paceSec }) =>
            expect(paceSec).toBeLessThan(EASY_BAND.fastest),
        );
    });

    it('adds up: the splits, the km gaps and the headline gap agree', () => {
        const paces = EASY_SPLITS.map((split) => paceSecOf(split)!);
        const mean = paces.reduce((sum, pace) => sum + pace, 0) / paces.length;

        expect(mean).toBe(EASY_PAIR.now.paceSec);
        expect(-EASY_MATCH.duel!.net_gap_sec / paces.length).toBe(
            EASY_MATCH.pace.seconds_per_km,
        );
    });

    it("puts the opening's run on today in the week", () => {
        const today = DEMO_WEEK.find((day) => day.date === DEMO_TODAY);

        expect(today?.actual_km).toBe(EASY_PAIR.now.km);
    });

    it('reads as an improving trend', () => {
        expect(verdictScore(DEMO_TREND)).toBe('3 of 4 better');
        expect(verdictHeadline(DEMO_TREND)).toBe(
            "you're running better than your comparable earlier runs.",
        );
    });
});
