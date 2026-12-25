import { describe, expect, it } from 'vitest';

import { placeName, splitLocationLines } from './location';

describe('placeName', () => {
    it.each([
        [
            'Gelora Bung Karno, Jakarta Pusat, DKI Jakarta, Indonesia',
            'Gelora Bung Karno',
        ],
        ['Senayan', 'Senayan'],
    ])('reads the most local part of %s', (location, place) => {
        expect(placeName(location)).toBe(place);
    });
});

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
