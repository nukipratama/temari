import type { Point } from '@/lib/card/svg';
import type {
    CardFactsPayload,
    CardOptions,
    RunForm,
    SplitsPayload,
    WorkoutPayload,
} from '@/lib/card/types';
import type { HeroTone } from '@/lib/effort';

import { sessionName } from '@/lib/card/splits';
import { placeName } from '@/lib/location';
import { projectPolyline } from '@/lib/route';

/**
 * The run's facts as one print reads them: the server payload with the
 * athlete's chip toggles applied, plus the few values every style derives from
 * it. One resolution for every style, so "form follows the run" and the
 * numbers themselves cannot drift between styles.
 */
export interface PrintFacts {
    form: RunForm;
    tone: HeroTone;
    /** The one word a card marks out: a new best, else a rarity from uncommon up. */
    pill: string | null;
    /** What the run was, e.g. `easy run` or `intervals`. */
    kind: string;
    /** The workout's reps or blocks, e.g. `6 × 800 m`, when the run shows them. */
    shape: string | null;
    km: string;
    time: string;
    pace: string | null;
    heartRate: string | null;
    elevation: string | null;
    place: string | null;
    /** The place, then its city. */
    placeLines: [string, string | null] | null;
    weather: string | null;
    date: string;
    clock: string;
    serial: string;
    polyline: string | null;
    raceName: string | null;
    kms: Array<{ pace: string }>;
    partialKm: { distance_m: number; pace: string } | null;
    flavor: string | null;
    splits: SplitsPayload | null;
}

/**
 * Whether a run has the fact behind a chip at all. A chip for a fact the run
 * lacks is hidden rather than disabled, so this decides what the popup draws.
 */
export function hasFact(
    facts: CardFactsPayload,
    key: keyof CardOptions,
): boolean {
    switch (key) {
        case 'hr':
            return facts.heart_rate !== null;
        case 'elevation':
            return facts.elevation !== null;
        case 'weather':
            return facts.weather !== null;
    }
}

export function hasRoute(facts: { polyline: string | null }): boolean {
    return tracePoints(facts.polyline, 1, 1) !== null;
}

export function hasSplits(facts: CardFactsPayload): boolean {
    return (facts.splits?.segments.length ?? 0) > 0;
}

export function printFacts(
    payload: CardFactsPayload,
    options: CardOptions,
): PrintFacts {
    const race = payload.form === 'race';
    const workout = race ? null : payload.workout;
    const place = payload.place?.toLowerCase() ?? null;

    return {
        form: payload.form,
        tone: race ? 'race' : payload.effort,
        pill: pillOf(payload),
        kind: workout?.type ?? payload.kind,
        shape: shapeOf(workout, payload.splits),
        km: payload.km,
        time: payload.time,
        pace: payload.pace,
        heartRate: options.hr ? payload.heart_rate : null,
        elevation: options.elevation ? payload.elevation : null,
        place: place === null ? null : placeName(place),
        placeLines: place === null ? null : [placeName(place), cityOf(place)],
        weather: options.weather ? payload.weather : null,
        date: payload.date,
        clock: payload.clock,
        serial: payload.serial,
        polyline: payload.polyline,
        raceName: payload.race_name,
        kms: payload.km_paces.map((pace) => ({ pace })),
        partialKm: payload.partial_km,
        flavor: payload.flavor,
        splits: payload.splits,
    };
}

function cityOf(place: string): string | null {
    return place.split(', ')[1] ?? null;
}

function pillOf(payload: CardFactsPayload): string | null {
    if (payload.new_best) return 'new best';

    return payload.rarity === 'common' ? null : payload.rarity;
}

function shapeOf(
    workout: WorkoutPayload | null,
    splits: SplitsPayload | null,
): string | null {
    if (workout === null) return null;
    if (workout.type === 'tempo') return blocksOf(workout.blocks);

    return splits === null ? null : sessionName(splits);
}

function blocksOf(blocks: WorkoutPayload['blocks']): string | null {
    if (blocks === null) return null;

    return blocks.count > 1
        ? `${blocks.count} × ${blocks.minutes} min`
        : `${blocks.minutes} min`;
}

/**
 * The run's trace fitted to a box, or null when there is nothing drawable — a
 * polyline that decodes to fewer than two points is as route-less as no
 * polyline at all, so the drawing itself decides which branch a style runs.
 */
export function tracePoints(
    polyline: string | null,
    width: number,
    height: number,
): Point[] | null {
    // The server projector decoded every point; the cap here is high enough to
    // keep a 40 km trace whole rather than to smooth it.
    return projectPolyline(polyline, width, height, 0, 4000)?.points ?? null;
}
