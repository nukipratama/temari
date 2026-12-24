import { describe, expect, it } from 'vitest';

import type { Mood } from '@/types/inertia';

import { MOOD_ORDER } from './mood';

const ALL_MOODS: Mood[] = [
    'blazing',
    'easy',
    'gassed',
    'wobbly',
    'overloaded',
    'chill',
];

describe('mood', () => {
    describe('MOOD_ORDER', () => {
        it('lists every mood exactly once', () => {
            const byName = (a: Mood, b: Mood) => a.localeCompare(b);
            expect([...MOOD_ORDER].sort(byName)).toEqual(
                [...ALL_MOODS].sort(byName),
            );
        });
    });
});
