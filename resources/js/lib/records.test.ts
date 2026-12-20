import { describe, expect, it } from 'vitest';

import { formatRecord, RECORD_CATEGORIES } from './records';

describe('records', () => {
    it('formats a distance record as a finish time and a pace window as a pace', () => {
        expect(formatRecord(6305, 'distance')).toBe('1:45:05');
        expect(formatRecord(1712, 'distance')).toBe('28:32');
        expect(formatRecord(287.4, 'pace')).toBe('4:47');
    });

    it('says what a run has to do to set each record', () => {
        expect(RECORD_CATEGORIES.marathon.sets).toBe('run 42.2 km');
        expect(RECORD_CATEGORIES.best_60min.sets).toBe('run 60 min');
    });
});
