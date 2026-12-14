import type {
    CardFactsPayload,
    SplitSegment,
    SplitsPayload,
} from '@/lib/card/types';

import { makeCardFacts } from '@/test/cardFacts';

function kmSplits(
    seconds: number[],
    partial?: [number, number],
): SplitSegment[] {
    const segments: SplitSegment[] = seconds.map((each) => ({
        kind: 'km',
        metres: 1000,
        seconds: each,
    }));
    if (partial !== undefined) {
        segments.push({
            kind: 'partial',
            metres: partial[0],
            seconds: (partial[1] * partial[0]) / 1000,
        });
    }

    return segments;
}

function session(
    warmup: [number, number],
    repMetres: number,
    repPaces: number[],
    recovery: [number, number],
    cooldown: [number, number],
): SplitSegment[] {
    const segments: SplitSegment[] = [
        {
            kind: 'warmup',
            metres: warmup[0],
            seconds: (warmup[0] / 1000) * warmup[1],
        },
    ];
    repPaces.forEach((pace, i) => {
        segments.push({
            kind: 'rep',
            metres: repMetres,
            seconds: (repMetres / 1000) * pace,
        });
        if (i < repPaces.length - 1) {
            segments.push({
                kind: 'recovery',
                metres: recovery[0],
                seconds: recovery[1],
            });
        }
    });
    segments.push({
        kind: 'cooldown',
        metres: cooldown[0],
        seconds: (cooldown[0] / 1000) * cooldown[1],
    });

    return segments;
}

/** The four runs the splits layout was picked on (an easy 6.4, a 21.1 long run, 6×800 and 12×400), plus a 400-800-1200-800-400 pyramid. */
export const SPLIT_RUNS: Record<
    'easy' | 'long' | 'eight' | 'four' | 'pyramid',
    SplitsPayload
> = {
    easy: {
        mode: 'splits',
        segments: kmSplits([362, 365, 367, 371, 374, 378], [400, 380]),
    },
    long: {
        mode: 'splits',
        segments: kmSplits(
            [
                345, 343, 344, 341, 340, 338, 337, 336, 334, 333, 331, 330, 329,
                327, 326, 324, 322, 320, 317, 314, 310,
            ],
            [100, 298],
        ),
    },
    eight: {
        mode: 'reps',
        segments: session(
            [2000, 355],
            800,
            [247, 246, 245, 245, 244, 241],
            [270, 120],
            [1500, 365],
        ),
    },
    four: {
        mode: 'reps',
        segments: session(
            [2000, 350],
            400,
            [232, 230, 229, 231, 228, 229, 227, 228, 226, 227, 225, 222],
            [200, 90],
            [1500, 362],
        ),
    },
    pyramid: {
        mode: 'reps',
        segments: [
            { kind: 'warmup', metres: 2000, seconds: 710 },
            { kind: 'rep', metres: 400, seconds: 92 },
            { kind: 'recovery', metres: 200, seconds: 90 },
            { kind: 'rep', metres: 800, seconds: 190 },
            { kind: 'recovery', metres: 200, seconds: 90 },
            { kind: 'rep', metres: 1200, seconds: 292 },
            { kind: 'recovery', metres: 200, seconds: 90 },
            { kind: 'rep', metres: 800, seconds: 191 },
            { kind: 'recovery', metres: 200, seconds: 90 },
            { kind: 'rep', metres: 400, seconds: 90 },
            { kind: 'cooldown', metres: 1500, seconds: 540 },
        ],
    },
};

export function splitFacts(
    run: keyof typeof SPLIT_RUNS,
    overrides: Partial<CardFactsPayload> = {},
): CardFactsPayload {
    const splits = SPLIT_RUNS[run];
    const metres = splits.segments.reduce((total, s) => total + s.metres, 0);

    return makeCardFacts({
        form: run === 'long' ? 'long' : 'easy',
        kind: run === 'long' ? 'LONG RUN' : 'EASY RUN',
        km: (metres / 1000).toFixed(2),
        distance_km: metres / 1000,
        splits,
        ...overrides,
    });
}
