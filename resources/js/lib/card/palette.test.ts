import { describe, expect, it } from 'vitest';

import {
    CREAM,
    HORIZON,
    INK,
    PRINT_TONES,
    SKY,
    STICKER_INK_HEX,
    WHITE,
} from '@/lib/card/palette';

function luminance(hex: string): number {
    const [r = 0, g = 0, b = 0] = [1, 3, 5].map((at) => {
        const channel = parseInt(hex.slice(at, at + 2), 16) / 255;

        return channel <= 0.04045
            ? channel / 12.92
            : ((channel + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(a: string, b: string): number {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return ((light ?? 0) + 0.05) / ((dark ?? 0) + 0.05);
}

describe('card export palette', () => {
    it('sets dark text on citrus and lime, cream on every dark ground', () => {
        expect(PRINT_TONES.steady.ink).toBe(SKY);
        expect(PRINT_TONES.race.ink).toBe(SKY);
        for (const tone of ['easy', 'hard', 'rest', 'unknown'] as const) {
            expect(PRINT_TONES[tone].ink, tone).toBe(CREAM);
            expect(PRINT_TONES[tone].accent, tone).toBe(HORIZON);
        }
        expect(PRINT_TONES.race.ground).toBe(HORIZON);
    });

    it('keeps text readable on every ground, pill and paper', () => {
        for (const [name, tone] of Object.entries(PRINT_TONES)) {
            expect(contrast(tone.ink, tone.ground), name).toBeGreaterThan(4.5);
            expect(contrast(tone.accentInk, tone.accent), name).toBeGreaterThan(
                4.5,
            );
            expect(contrast(tone.onPaper, CREAM), name).toBeGreaterThan(4.5);
        }
    });

    it('offers a sticker in white or in ink', () => {
        expect(STICKER_INK_HEX).toEqual({ white: WHITE, black: INK });
    });
});
