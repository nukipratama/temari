import type { Effort, Rarity } from '@/types/inertia';

/** Which composition the run earns, resolved server-side in `CardFacts`. */
export type RunForm = 'easy' | 'long' | 'race' | 'pr' | 'nogps';

export const CARD_STYLES = ['run', 'pass', 'map', 'splits'] as const;
export type CardStyle = (typeof CARD_STYLES)[number];

export const PRINT_KINDS = ['card', 'sticker'] as const;
export type PrintKind = (typeof PRINT_KINDS)[number];

export const STICKER_STYLES = [
    'ring',
    'stats',
    'figure',
    'trace',
    'line',
    'splitbars',
] as const;
export type StickerStyle = (typeof STICKER_STYLES)[number];

export const STICKER_INKS = ['white', 'black'] as const;
export type StickerInk = (typeof STICKER_INKS)[number];

/** Everything that decides which image a print is, apart from the facts. */
export type PrintTarget =
    | { kind: 'card'; style: CardStyle }
    | { kind: 'sticker'; style: StickerStyle; ink: StickerInk };

/** Every export is 1080 wide and as tall as what it draws. */
export const CARD_WIDTH = 1080;

/** The share of the export's width a sticker's drawing spans. */
export const STICKER_SPAN = 0.9;

/** A quality session the run was, and the blocks a tempo ran when the day's judge measured them. */
export interface WorkoutPayload {
    type: 'intervals' | 'tempo';
    blocks: { count: number; minutes: number } | null;
}

export type SplitKind =
    'km' | 'partial' | 'warmup' | 'rep' | 'recovery' | 'cooldown';

/** One stretch of the run as the splits layout charts it, in run order. */
export interface SplitSegment {
    kind: SplitKind;
    metres: number;
    seconds: number;
}

/** A run's km splits, or its judged reps with the stretches around them. */
export interface SplitsPayload {
    mode: 'splits' | 'reps';
    /** What the reps were set by, in reps mode: a time (`4 × 4 min`) or a distance (`6 × 800 m`). */
    by?: 'time' | 'distance';
    segments: SplitSegment[];
}

/** The card payload the run page ships, straight off `CardFacts::toArray()`. */
export interface CardFactsPayload {
    form: RunForm;
    effort: Effort;
    rarity: Rarity;
    new_best: boolean;
    kind: string;
    km: string;
    time: string;
    pace: string | null;
    heart_rate: string | null;
    elevation: string | null;
    place: string | null;
    weather: string | null;
    date: string;
    clock: string;
    serial: string;
    polyline: string | null;
    race_name: string | null;
    /** Every full km's "M:SS"; the part km the run ended on is `partial_km`. */
    km_paces: string[];
    partial_km: { distance_m: number; pace: string } | null;
    /** The run's share caption, null until the speech is generated. */
    flavor: string | null;
    workout: WorkoutPayload | null;
    /** Null when `splits_unavailable` says why, or when the run is neither a session nor a race. */
    splits: SplitsPayload | null;
    splits_unavailable: string | null;
}

/**
 * The optional facts the athlete toggles in the share popup. Everything else —
 * distance, time, pace, route, date, place and the wordmark — is on every card
 * and has no switch.
 */
export interface CardOptions {
    hr: boolean;
    elevation: boolean;
    weather: boolean;
}

/** What the share popup opens with: every fact on. */
export const ALL_FACTS: CardOptions = {
    hr: true,
    elevation: true,
    weather: true,
};
