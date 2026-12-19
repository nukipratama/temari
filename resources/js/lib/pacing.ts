import type { PlannedSplit } from '@/types/inertia';

import { formatRaceTime } from '@/lib/pace';
import { PACING_MAX_POSITION, PACING_STEP_PERCENT } from '@/types/generated';

export const PACING_POSITIONS = Array.from(
    { length: PACING_MAX_POSITION * 2 + 1 },
    (_, index) => index - PACING_MAX_POSITION,
);

/** A position's spread, second half over first: "−0.5%", "+1.5%", or "even". */
export function spreadLabel(position: number): string {
    if (position === 0) {
        return 'even';
    }

    return `${position < 0 ? '−' : '+'}${Math.abs(position) * PACING_STEP_PERCENT}%`;
}

export function directionLabel(position: number): string {
    if (position === 0) {
        return 'even';
    }

    return position < 0 ? 'start slower' : 'start faster';
}

/** The slider's spoken value: "start slower, −0.5%", or "even". */
export function pacingValueText(position: number): string {
    return position === 0
        ? 'even'
        : `${directionLabel(position)}, ${spreadLabel(position)}`;
}

/** Where a split ends: its km number, or the distance run to one decimal for an odd-length last km. */
export function splitEndLabel(
    split: Readonly<Pick<PlannedSplit, 'km' | 'distance_m'>>,
    splits: readonly Readonly<Pick<PlannedSplit, 'distance_m'>>[],
): string {
    if (split.distance_m === 1000) {
        return `${split.km}`;
    }
    const end = splits
        .slice(0, split.km)
        .reduce((sum, each) => sum + each.distance_m, 0);

    return (end / 1000).toFixed(1);
}

/** The first and second half's time, the km that crosses halfway shared pro rata. */
export function halves(splits: readonly PlannedSplit[]): [number, number] {
    const total = splits.reduce((sum, split) => sum + split.time_sec, 0);
    const half = splits.reduce((sum, split) => sum + split.distance_m, 0) / 2;
    let covered = 0;
    let elapsed = 0;
    for (const split of splits) {
        if (covered + split.distance_m >= half) {
            const first = Math.round(
                elapsed +
                    (split.time_sec * (half - covered)) / split.distance_m,
            );

            return [first, total - first];
        }
        covered += split.distance_m;
        elapsed += split.time_sec;
    }

    return [total, 0];
}

/** Even pace over the whole distance, in seconds per km. */
export function evenPace(splits: readonly PlannedSplit[]): number {
    const distance = splits.reduce((sum, split) => sum + split.distance_m, 0);

    return distance === 0
        ? 0
        : (splits.reduce((sum, split) => sum + split.time_sec, 0) * 1000) /
              distance;
}

/** A km's speed on the slider's full reach, 0 at its slowest pace and 1 at its fastest. */
export function speedShare(paceSecPerKm: number, even: number): number {
    const reach = (PACING_MAX_POSITION * PACING_STEP_PERCENT) / 100;
    const slowest = even * (1 + reach);
    const fastest = even * (1 - reach);
    if (slowest === fastest) {
        return 0.5;
    }

    return Math.min(
        1,
        Math.max(0, (slowest - paceSecPerKm) / (slowest - fastest)),
    );
}

/** "30:57 / 30:03": the first half's time over the second's. */
export function halvesLabel(splits: readonly PlannedSplit[]): string {
    const [first, second] = halves(splits);

    return `${formatRaceTime(first)} / ${formatRaceTime(second)}`;
}
