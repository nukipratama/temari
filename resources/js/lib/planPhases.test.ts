import { describe, expect, it } from 'vitest';

import type { SeasonSummaryWeek } from './plan';

import { phaseGroupKey } from './planPhases';

function week(overrides: Partial<SeasonSummaryWeek> = {}): SeasonSummaryWeek {
    return {
        week_start: '2026-06-15',
        phase: 'base',
        zone: 'block',
        type: 'history',
        planned_km: 30,
        actual_km: null,
        sessions: 5,
        adherence_pct: null,
        ...overrides,
    };
}

describe('phaseGroupKey', () => {
    it('reads a block week’s own phase', () => {
        expect(phaseGroupKey(week({ zone: 'block', phase: 'peak' }))).toBe(
            'peak',
        );
    });

    it('collapses any general-zone week to the shared "general" key, whatever its own phase', () => {
        expect(phaseGroupKey(week({ zone: 'general', phase: 'build' }))).toBe(
            'general',
        );
        expect(phaseGroupKey(week({ zone: 'general', phase: 'deload' }))).toBe(
            'general',
        );
    });
});
