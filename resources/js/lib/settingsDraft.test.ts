import { describe, expect, it } from 'vitest';

import {
    briefingTimeProblem,
    changesByGroup,
    longRunProblem,
    runDaysProblem,
    saveProblem,
    saveRequest,
    type SettingsValues,
    snapToSlot,
    zoneProblems,
} from './settingsDraft';

const SAVED: SettingsValues = {
    theme: 'system',
    notifications: {
        notifications_enabled: true,
        briefing_push_enabled: true,
        briefing_push_minute: null,
        telegram_enabled: true,
        push_enabled: true,
    },
    training: {
        experience_level: 'experienced',
        sessions_per_week: 4,
        run_days: [1, 3, 5, 6],
        long_run_day: 6,
    },
    zones: {
        max_hr: 180,
        resting_hr: 55,
        bounds: { Z1: 116, Z2: 138, Z3: 154, Z4: 168, Z5: 176 },
    },
};

const NO_CHANGES = { theme: 0, notifications: 0, training: 0, zones: 0 };

describe('changesByGroup', () => {
    it('counts nothing when every value is the saved one', () => {
        expect(changesByGroup(SAVED, structuredClone(SAVED))).toEqual(
            NO_CHANGES,
        );
    });

    it('counts each switch on its own', () => {
        const changes = changesByGroup(SAVED, {
            ...SAVED,
            theme: 'dark',
            notifications: {
                ...SAVED.notifications,
                telegram_enabled: false,
                briefing_push_minute: 330,
            },
        });

        expect(changes).toEqual({ ...NO_CHANGES, theme: 1, notifications: 2 });
    });

    it('counts sessions, days and the long run together as one change', () => {
        const changes = changesByGroup(SAVED, {
            ...SAVED,
            training: {
                ...SAVED.training,
                sessions_per_week: 3,
                run_days: [1, 3, 5],
                long_run_day: 5,
            },
        });

        expect(changes.training).toBe(1);
    });

    it('ignores the order days were picked in', () => {
        const changes = changesByGroup(SAVED, {
            ...SAVED,
            training: { ...SAVED.training, run_days: [6, 5, 3, 1] },
        });

        expect(changes.training).toBe(0);
    });

    it('counts all five zone bounds as one change, beside max and resting', () => {
        const changes = changesByGroup(SAVED, {
            ...SAVED,
            zones: {
                max_hr: 190,
                resting_hr: 55,
                bounds: { Z1: 121, Z2: 145, Z3: 162, Z4: 177, Z5: 186 },
            },
        });

        expect(changes.zones).toBe(2);
    });
});

describe('runDaysProblem', () => {
    it.each([
        [4, [1, 3, 5, 6], null],
        [4, [], null],
        [4, null, null],
        [4, [1, 3, 5], 'pick 1 more day to match 4x a week'],
        [5, [1, 3], 'pick 3 more days to match 5x a week'],
        [3, [1, 3, 5, 6], 'take 1 day away to match 3x a week'],
        [2, [1, 3, 5, 6], 'take 2 days away to match 2x a week'],
        [null, [1], 'pick how many times a week'],
    ])('%s sessions with days %j says %s', (sessions, days, problem) => {
        expect(
            runDaysProblem({
                ...SAVED.training,
                sessions_per_week: sessions,
                run_days: days,
            }),
        ).toBe(problem);
    });
});

describe('longRunProblem', () => {
    it.each([
        [[1, 3, 5, 6], 6, null],
        [[1, 3, 5, 6], null, 'pick the long run day'],
        [[1, 3, 5, 6], 0, 'pick the long run day'],
        [[], null, null],
        [null, null, null],
        [null, 6, null],
    ])('days %j with the long run on %s says %s', (days, longRun, problem) => {
        expect(
            longRunProblem({
                ...SAVED.training,
                run_days: days,
                long_run_day: longRun,
            }),
        ).toBe(problem);
    });
});

describe('zoneProblems', () => {
    it('finds none in ordered zones', () => {
        expect(zoneProblems(SAVED.zones)).toEqual({
            max_hr: undefined,
            resting_hr: undefined,
            bounds: undefined,
            badBounds: [],
        });
    });

    it.each([119, 221, Number.NaN])('refuses a max HR of %s', (max_hr) => {
        expect(zoneProblems({ ...SAVED.zones, max_hr }).max_hr).toBe(
            'needs to be 120 to 220',
        );
    });

    it.each([120, 220])('takes a max HR of %s', (max_hr) => {
        expect(zoneProblems({ ...SAVED.zones, max_hr }).max_hr).toBeUndefined();
    });

    it.each([29, 91])('refuses a resting HR of %s', (resting_hr) => {
        expect(zoneProblems({ ...SAVED.zones, resting_hr }).resting_hr).toBe(
            'needs to be 30 to 90',
        );
    });

    it('names the zones that do not start above the one before', () => {
        const { bounds, badBounds } = zoneProblems({
            ...SAVED.zones,
            bounds: { ...SAVED.zones.bounds, Z1: 50, Z3: 138 },
        });

        expect(badBounds).toEqual(['Z1', 'Z3']);
        expect(bounds).toMatch(/start above the one before it/);
    });

    it('treats an emptied bound as out of order', () => {
        const { badBounds } = zoneProblems({
            ...SAVED.zones,
            bounds: { ...SAVED.zones.bounds, Z2: Number.NaN },
        });

        expect(badBounds).toEqual(['Z2', 'Z3']);
    });

    it('refuses a Z5 that starts at or past the open end the server takes', () => {
        const zones = {
            ...SAVED.zones,
            bounds: { ...SAVED.zones.bounds, Z5: 999 },
        };

        expect(zoneProblems(zones)).toMatchObject({
            bounds: 'Z5 needs to start below 999',
            badBounds: ['Z5'],
        });
        expect(
            saveProblem({ ...SAVED, zones }, { ...NO_CHANGES, zones: 1 }),
        ).toBe('Z5 needs to start below 999');
    });
});

describe('briefingTimeProblem', () => {
    it.each([
        [null, null],
        [21 * 60 + 59, null],
        [22 * 60, 'needs to be before 22:00'],
    ])('for minute %s says %s', (minute, problem) => {
        expect(
            briefingTimeProblem({
                ...SAVED.notifications,
                briefing_push_minute: minute,
            }),
        ).toBe(problem);
    });
});

describe('saveProblem', () => {
    const broken: SettingsValues = {
        ...SAVED,
        training: { ...SAVED.training, run_days: [1] },
        zones: { ...SAVED.zones, max_hr: 300 },
        notifications: {
            ...SAVED.notifications,
            briefing_push_minute: 23 * 60,
        },
    };

    it('says nothing about a group that has not changed', () => {
        expect(saveProblem(broken, NO_CHANGES)).toBeNull();
    });

    it.each([
        ['training', 'pick 3 more days to match 4x a week'],
        ['zones', 'max HR needs to be 120 to 220'],
        ['notifications', 'briefing time needs to be before 22:00'],
    ])('names what is wrong in changed %s', (group, reason) => {
        expect(saveProblem(broken, { ...NO_CHANGES, [group]: 1 })).toBe(reason);
    });

    it('asks for the long run day only once the days fit the week', () => {
        const changes = { ...NO_CHANGES, training: 1 };
        const training = { ...SAVED.training, long_run_day: null };

        expect(
            saveProblem(
                { ...SAVED, training: { ...training, run_days: [1, 3, 5] } },
                changes,
            ),
        ).toBe('pick 1 more day to match 4x a week');
        expect(saveProblem({ ...SAVED, training }, changes)).toBe(
            'pick the long run day',
        );
    });

    it('names resting HR and zones out of order', () => {
        const changes = { ...NO_CHANGES, zones: 1 };

        expect(
            saveProblem(
                { ...SAVED, zones: { ...SAVED.zones, resting_hr: 10 } },
                changes,
            ),
        ).toBe('resting HR needs to be 30 to 90');
        expect(
            saveProblem(
                {
                    ...SAVED,
                    zones: {
                        ...SAVED.zones,
                        bounds: { ...SAVED.zones.bounds, Z2: 100 },
                    },
                },
                changes,
            ),
        ).toBe('heart-rate zones need to go up in order');
    });
});

describe('snapToSlot', () => {
    it.each([
        [null, null],
        [330, 330],
        [310, 300],
    ])('turns %s into %s', (minute, snapped) => {
        expect(snapToSlot(minute)).toBe(snapped);
    });
});

describe('saveRequest', () => {
    it('sends every notification preference, with the time on its slot', () => {
        expect(
            saveRequest('notifications', {
                ...SAVED,
                notifications: {
                    ...SAVED.notifications,
                    briefing_push_minute: 310,
                },
            }),
        ).toEqual({
            url: '/profile/notifications',
            data: { ...SAVED.notifications, briefing_push_minute: 300 },
        });
    });

    it('sends every training preference with its picked days', () => {
        expect(saveRequest('training', SAVED)).toEqual({
            url: '/settings/training-preferences',
            data: SAVED.training,
        });
    });

    it('sends null when every day was cleared', () => {
        expect(
            saveRequest('training', {
                ...SAVED,
                training: { ...SAVED.training, run_days: [] },
            }),
        ).toEqual({
            url: '/settings/training-preferences',
            data: { ...SAVED.training, run_days: null },
        });
    });

    it('rebuilds the five zone pairs from their lower bounds', () => {
        expect(saveRequest('zones', SAVED)).toEqual({
            url: '/settings/zones',
            data: {
                max_hr: 180,
                resting_hr: 55,
                zones: [
                    { lo: 116, hi: 138 },
                    { lo: 138, hi: 154 },
                    { lo: 154, hi: 168 },
                    { lo: 168, hi: 176 },
                    { lo: 176, hi: 999 },
                ],
            },
        });
    });
});
