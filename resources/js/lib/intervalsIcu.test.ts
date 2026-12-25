import { describe, expect, it } from 'vitest';

import { intervalsIcuProblem } from './intervalsIcu';

describe('intervalsIcuProblem', () => {
    it.each([
        ['no_threshold_hr', /set your threshold heart rate/],
        ['unreachable', /trying again/],
        ['broken', /reconnect it in settings/],
    ] as const)('says what to do about %s', (status, line) => {
        expect(intervalsIcuProblem(status)).toMatch(line);
    });

    it('says nothing when the workout went out or none was due', () => {
        expect(intervalsIcuProblem('sent')).toBeNull();
        expect(intervalsIcuProblem(null)).toBeNull();
    });
});
