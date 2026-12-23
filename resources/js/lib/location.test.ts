import { describe, expect, it } from 'vitest';

import { splitLocationLines } from './location';

describe('splitLocationLines', () => {
    it.each([
        ['Senayan', ['Senayan', null]],
        ['Senayan, Jakarta Pusat', ['Senayan', 'Jakarta Pusat']],
        [
            'Gelora Bung Karno, Jakarta Pusat, DKI Jakarta, Indonesia',
            ['Gelora Bung Karno, Jakarta Pusat', 'DKI Jakarta, Indonesia'],
        ],
    ])('splits %s into a place and its region', (location, lines) => {
        expect(splitLocationLines(location)).toEqual(lines);
    });
});
