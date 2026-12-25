import { describe, expect, it } from 'vitest';

import type { WeekPlan, WeekPlanDay } from '@/types/inertia';

import {
    makeDay,
    makeRestDay,
    makeTempoDay,
    makeWeekPlan,
    TODAY,
    weekSnapshot,
} from '@/test/weekPlan';

import { dayHero, missedRow, sessionDetails, todayHero } from './todayHero';

function heroFor(
    today: Partial<WeekPlanDay>,
    overrides: Partial<WeekPlan> = {},
) {
    const plan = makeWeekPlan(today, overrides);

    return todayHero(
        plan,
        plan.days.find((day) => day.date === TODAY) ?? null,
        weekSnapshot,
    );
}

describe('todayHero', () => {
    it('opens a day still ahead on its distance, effort color and pace', () => {
        expect(heroFor({})).toEqual({
            tone: 'easy',
            day: 0,
            week: 0.5,
            pose: 'neutral',
            figure: '8.0',
            unit: 'km',
            facts: ['easy day', 'to run', '6:00/km'],
        });
    });

    it('gives the work of a hard day without its range or approximate distance', () => {
        expect(heroFor(makeTempoDay()).facts).toEqual([
            'tempo day',
            'to run',
            '20 min at 5:00/km',
        ]);
        expect(heroFor({ session_type: 'interval' }).tone).toBe('hard');
    });

    it('keeps the heart-rate cap as the target of a capped day', () => {
        expect(heroFor({ hr_cap_bpm: 152 }).facts).toContain('under 152 bpm');
    });

    it('calls a long run and named work by their own names', () => {
        expect(heroFor({ session_type: 'long' }).facts[0]).toBe('long run');
        expect(heroFor(makeTempoDay({ goal_pace: 'half' })).facts[0]).toBe(
            'goal pace',
        );
        expect(
            heroFor(makeTempoDay({ goal_pace: 'half', stepping_stone: true }))
                .facts[0],
        ).toBe('stepping-stone pace');
        expect(
            heroFor({
                session_type: 'interval',
                time_trial: { distance_m: 5_000, aim_time_sec: 1_410 },
            }).facts[0],
        ).toBe('time trial');
    });

    it.each([
        [
            'fast finish',
            { fast_finish: { pace_kind: '10k', pace_source: 'goal' } },
        ],
        [
            'goal-pace long',
            { race_long: { pace_kind: 'marathon', pace_source: 'goal' } },
        ],
        [
            'stepping-stone long',
            {
                race_long: {
                    pace_kind: 'marathon',
                    pace_source: 'stepping_stone',
                },
            },
        ],
        [
            'marathon-pace long',
            { race_long: { pace_kind: 'marathon', pace_source: 'supported' } },
        ],
    ] as const)('shortens a long run with hard work to "%s"', (name, work) => {
        expect(heroFor({ session_type: 'long', ...work }).facts[0]).toBe(name);
    });

    it('fills the day ring with what was run, against the distance the day was judged at', () => {
        expect(
            heroFor({
                status: 'done',
                distance_km: 8,
                prescribed_km: 6,
                actual_km: 4.5,
                ran_pace_sec_per_km: 380,
            }),
        ).toMatchObject({
            day: 0.75,
            pose: 'blazing',
            figure: '4.5',
            unit: 'km',
            facts: ['easy day', 'of 6.0\u00a0km', '6:20/km'],
        });
    });

    it('measures a run not judged yet against the planned distance', () => {
        const hero = heroFor({ actual_km: 6 });

        expect(hero.day).toBe(0.75);
        expect(hero.facts).toEqual(['easy day', 'of 8.0\u00a0km']);
    });

    it('rests in the dark color with the week beside it', () => {
        expect(heroFor(makeRestDay())).toEqual({
            tone: 'rest',
            day: null,
            week: 0.5,
            pose: 'sleepy',
            figure: 'rest',
            facts: ['16.0 of 32.0 km', 'this week'],
        });
    });

    it('shows the distance of a rest day that got run anyway', () => {
        expect(heroFor(makeRestDay({ actual_km: 4.2 }))).toMatchObject({
            figure: '4.2',
            unit: 'km',
            facts: ['rest day', 'run anyway'],
        });
    });

    it('turns a skipped day into rest and names what was skipped', () => {
        expect(heroFor(makeTempoDay({ skipped: true }))).toMatchObject({
            tone: 'rest',
            day: null,
            figure: 'rest',
            facts: ['tempo skipped', '16.0 of 32.0 km', 'this week'],
        });
    });

    it('keeps the short name of a skipped fast-finish long run', () => {
        expect(
            heroFor(
                makeTempoDay({
                    session_type: 'long',
                    skipped: true,
                    fast_finish: { pace_kind: '10k', pace_source: 'goal' },
                }),
            ).facts[0],
        ).toBe('fast finish skipped');
    });

    it('shows the run on a skipped day that was run after all', () => {
        expect(
            heroFor(makeTempoDay({ skipped: true, actual_km: 5 })),
        ).toMatchObject({
            tone: 'steady',
            figure: '5.0',
            unit: 'km',
            facts: ['tempo day', 'of 8.0\u00a0km'],
        });
    });

    describe('on race day', () => {
        const race_today = {
            name: 'Jakarta Half',
            distance_km: 21.1,
            goal_time_sec: 6_300,
        };

        it('leads with the goal time and the pace it needs', () => {
            expect(heroFor({ session_type: 'race' }, { race_today })).toEqual({
                tone: 'race',
                day: 0,
                week: 0.5,
                pose: 'blazing',
                figure: '1:45:00',
                facts: ['Jakarta Half', 'race day', '4:59/km'],
            });
        });

        it('leads with the distance when no goal time is set', () => {
            expect(
                heroFor(
                    { session_type: 'race' },
                    { race_today: { ...race_today, goal_time_sec: null } },
                ),
            ).toMatchObject({
                figure: '21.1',
                unit: 'km',
                facts: ['Jakarta Half', 'race day', 'to race'],
            });
        });

        it('leaves an unnamed race unnamed', () => {
            const unnamed = { race_today: { ...race_today, name: null } };

            expect(heroFor({ session_type: 'race' }, unnamed).facts).toEqual([
                'race day',
                '4:59/km',
            ]);
            expect(
                heroFor({ session_type: 'race', actual_km: 21.1 }, unnamed)
                    .facts[0],
            ).toBe('race day');
        });

        it('turns to the distance run, with the goal beside it, once it is run', () => {
            expect(
                heroFor(
                    { session_type: 'race', actual_km: 21.1 },
                    { race_today },
                ),
            ).toMatchObject({
                tone: 'race',
                day: 1,
                figure: '21.1',
                unit: 'km',
                facts: ['Jakarta Half', 'run', 'goal 1:45:00'],
            });
        });
    });

    it('shows the week so far when there is no plan', () => {
        expect(todayHero(null, null, weekSnapshot)).toEqual({
            tone: 'rest',
            day: null,
            week: null,
            pose: 'neutral',
            figure: '16.0',
            unit: 'km',
            facts: ['this week', '3 runs', 'no plan yet'],
        });
        expect(
            todayHero(null, null, { ...weekSnapshot, runs: 1 }).facts,
        ).toContain('1 run');
        expect(todayHero(null, null, null)).toMatchObject({
            figure: '0.0',
            unit: 'km',
            facts: ['this week', '0 runs', 'no plan yet'],
        });
    });

    it('still shows the week when the plan has nothing for today', () => {
        expect(todayHero(makeWeekPlan(), null, weekSnapshot)).toMatchObject({
            week: 0.5,
            figure: '16.0',
            unit: 'km',
            facts: ['this week', 'nothing planned today'],
        });
    });

    it('has no week to fill when the week plans no distance', () => {
        expect(heroFor({}, { planned_km_this_week: 0 }).week).toBeNull();
    });

    it('gives a word and a goal time no unit', () => {
        const race_today = {
            name: null,
            distance_km: 21.1,
            goal_time_sec: 6_300,
        };

        expect(heroFor(makeRestDay()).unit).toBeUndefined();
        expect(heroFor(makeTempoDay({ skipped: true })).unit).toBeUndefined();
        expect(
            heroFor({ session_type: 'race' }, { race_today }).unit,
        ).toBeUndefined();
    });
});

describe('missedRow', () => {
    it('names the session that can still move and opens its day in Plan', () => {
        const plan = makeWeekPlan(
            {},
            {
                missed_yesterday: '2026-01-06',
                days: [
                    makeTempoDay({
                        date: '2026-01-06',
                        distance_km: 7,
                        status: 'missed',
                    }),
                    makeDay(),
                ],
            },
        );

        expect(missedRow(plan)).toEqual({
            label: 'missed: tempo, 7.0 km',
            action: 'move it',
            href: '/plan?day=2026-01-06',
        });
    });

    it('stays away when nothing from yesterday can move', () => {
        expect(missedRow(makeWeekPlan())).toBeUndefined();
        expect(missedRow(null)).toBeUndefined();
    });
});

describe('sessionDetails', () => {
    it('gives a hard day its full target, shape, purpose and reason', () => {
        expect(
            sessionDetails(
                makeTempoDay({
                    purpose: 'comfortably hard.',
                    prescription_why: 'a notch down. the last one ran too hot.',
                }),
                null,
            ),
        ).toEqual([
            '20 min (~4 km) at 5:00/km',
            '15 min warm-up → 20 min (~4 km) at 5:00/km',
            'comfortably hard.',
            'a notch down. the last one ran too hot.',
        ]);
    });

    it('adds the pace range the hero leaves out', () => {
        const [main] = makeDay().segments;

        expect(
            sessionDetails(
                makeDay({
                    segments: [
                        {
                            ...main!,
                            pace_range: {
                                fast_sec_per_km: 340,
                                slow_sec_per_km: 380,
                            },
                        },
                    ],
                }),
                null,
            ),
        ).toEqual(['6:00/km (5:40–6:20)']);
    });

    it('repeats neither the target the hero already gave nor the fixed easy line', () => {
        expect(
            sessionDetails(
                makeDay({
                    purpose:
                        "easy means easy. slow enough to talk, that's the whole point.",
                }),
                null,
            ),
        ).toEqual([]);
    });

    it('keeps the pace of a heart-rate capped day as a hint', () => {
        expect(sessionDetails(makeDay({ hr_cap_bpm: 152 }), null)).toEqual([
            'about 6:00/km.',
        ]);
    });

    it('sets what was asked against what was run once the day is judged', () => {
        expect(
            sessionDetails(
                makeDay({
                    status: 'done',
                    prescribed_km: 6,
                    actual_km: 6.4,
                    ran_pace_sec_per_km: 380,
                }),
                null,
            ),
        ).toEqual(['asked 6.0 km · 6:00/km', 'ran 6.4 km · 6:20/km']);
    });

    it('states what rest does for the next easy run, when that is known', () => {
        expect(
            sessionDetails(makeRestDay(), {
                deltaSecPerKm: 12,
                direction: 'quicker',
            }),
        ).toEqual(['your easy runs after a rest day go 0:12/km quicker.']);
        expect(sessionDetails(makeRestDay(), null)).toEqual([]);
    });
});

describe('dayHero', () => {
    it('says where an unrun distance stands, as the page words it', () => {
        const day = makeDay({});

        expect(dayHero(day, null).facts).toContain('to run');
        expect(dayHero(day, null, 'planned').facts).toContain('planned');
    });
});
