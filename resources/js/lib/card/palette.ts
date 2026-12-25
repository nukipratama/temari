import type { StickerInk } from '@/lib/card/types';
import type { HeroTone } from '@/lib/effort';

/**
 * The fixed export palette. A shared image has no ground to follow, so every
 * value here is the literal light-ground token from `resources/css/app.css`
 * rather than a ground-reactive one — the popup chrome follows the ground, the
 * print never does.
 */
export const SKY = '#171f28';
export const SKY_2 = '#26303d';
export const HORIZON = '#ade047';
export const HORIZON_INK = '#546d23';
export const CREAM = '#f1f5f8';
export const CREAM_DEEP = '#e2e8ee';
export const LEAF_DEEP = '#256f4d';
export const CITRUS = '#c9971f';
export const CITRUS_INK = '#7b5c13';
export const EMBER_DEEP = '#8d2c3d';
export const INK = '#16181b';
export const LINE = '#bfc5cc';
export const WHITE = '#ffffff';

export const STICKER_INK_HEX: Record<StickerInk, string> = {
    white: WHITE,
    black: INK,
};

/** The colours a card takes from the run's effort, as the run page's hero paints them. */
export interface PrintTone {
    ground: string;
    ink: string;
    /** The ring, the fastest bar and the pill. */
    accent: string;
    accentInk: string;
    /** The effort's own colour where it draws on paper. */
    onPaper: string;
}

const onDark = (ground: string): PrintTone => ({
    ground,
    ink: CREAM,
    accent: HORIZON,
    accentInk: SKY,
    onPaper: ground,
});

const onLight = (ground: string, onPaper: string): PrintTone => ({
    ground,
    ink: SKY,
    accent: SKY,
    accentInk: CREAM,
    onPaper,
});

export const PRINT_TONES: Record<HeroTone, PrintTone> = {
    easy: onDark(LEAF_DEEP),
    steady: onLight(CITRUS, CITRUS_INK),
    hard: onDark(EMBER_DEEP),
    rest: onDark(SKY_2),
    unknown: onDark(SKY_2),
    race: onLight(HORIZON, HORIZON_INK),
};

export const SANS = 'Plus Jakarta Sans';
