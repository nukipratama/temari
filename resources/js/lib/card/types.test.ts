import { describe, expect, it } from 'vitest';

import {
    ALL_FACTS,
    CARD_STYLES,
    CARD_WIDTH,
    STICKER_SPAN,
} from '@/lib/card/types';

describe('card shapes', () => {
    it('exports every print 1080 wide, a sticker spanning 90% of it', () => {
        expect(CARD_WIDTH).toBe(1080);
        expect(STICKER_SPAN).toBe(0.9);
    });

    it('offers four styles, and opens the popup with every fact on', () => {
        expect(CARD_STYLES).toEqual(['broadsheet', 'ticket', 'topo', 'splits']);
        expect(Object.values(ALL_FACTS).every(Boolean)).toBe(true);
        expect(Object.keys(ALL_FACTS)).toEqual([
            'hr',
            'elevation',
            'weather',
            'badges',
        ]);
    });
});
