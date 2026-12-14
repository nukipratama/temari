import type { Rarity } from '@/types/inertia';

/** Which composition the run earns, resolved server-side in `CardFacts`. */
export type RunForm = 'easy' | 'long' | 'race' | 'pr' | 'nogps';

export const CARD_STYLES = ['broadsheet', 'ticket', 'topo', 'splits'] as const;
export type CardStyle = (typeof CARD_STYLES)[number];

export const CARD_ASPECTS = ['story', 'feed'] as const;
export type CardAspect = (typeof CARD_ASPECTS)[number];

export const PRINT_KINDS = ['card', 'sticker'] as const;
export type PrintKind = (typeof PRINT_KINDS)[number];

export const STICKER_STYLES = [
    'stats',
    'route',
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
    | { kind: 'card'; style: CardStyle; aspect: CardAspect }
    | { kind: 'sticker'; style: StickerStyle; ink: StickerInk };

/** The exported sticker's long side, margin included. */
export const STICKER_LONG_SIDE = 1080;

/** Both export shapes are 1080 wide; only the height changes. */
export const CARD_WIDTH = 1080;

/**
 * The story app's reserved bands. Every style holds its content inside this
 * window; the strip above and below is the card's own ground.
 */
export const SAFE_TOP = 270;
export const SAFE_BOTTOM = 1650;

export function cardHeight(aspect: CardAspect): number {
    return aspect === 'story' ? 1920 : 1080;
}

/** A label + value pair a ruled row prints. */
export type Cell = [string, string];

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
    rarity: Rarity;
    kind: string;
    km: string;
    distance_km: number;
    time: string;
    pace: string;
    heart_rate: string | null;
    elevation: string | null;
    place: string;
    place_short: string;
    weather: string | null;
    date_long: string;
    date_short: string;
    clock: string;
    badges: string[];
    serial: string;
    polyline: string | null;
    race_name: string | null;
    race_distance: string | null;
    pace_profile: number[];
    /** The run's speech headline, null until the speech is generated. */
    flavor: string | null;
    /** Null exactly when `splits_unavailable` says why. */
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
    badges: boolean;
    flavor: boolean;
}

export const ALL_FACTS: CardOptions = {
    hr: true,
    elevation: true,
    weather: true,
    badges: true,
    flavor: true,
};

/** What the share popup opens with: every fact but the flavor line, which is opt-in. */
export const DEFAULT_FACTS: CardOptions = { ...ALL_FACTS, flavor: false };
