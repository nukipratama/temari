import { describe, expect, it } from 'vitest';

import type { EditablePlanDay } from '@/lib/plan';
import type { PlanRaceCard } from '@/types/inertia';

import { editablePlanDay } from '@/components/catalogue/fixtures';

import { planHero } from './planHero';

const TODAY = '2026-06-17';

const RACE: PlanRaceCard = {
    state: 'ahead',
    race_id: 1,
    race_date: '2026-06-21',
    distance_m: 10_000,
    goal_time_sec: 3_600,
    name: 'City 10K',
    days_to_race: 4,
    finish_time_sec: null,
};

function hero(
    overrides: Partial<EditablePlanDay> = {},
    context: Partial<Parameters<typeof planHero>[1]> = {},
) {
    return planHero(
        editablePlanDay({
            date: '2026-06-18',
            status: 'planned',
            distance_km: 8,
            prescribed_km: null,
            actual_km: null,
            ...overrides,
        }),
        { today: TODAY, raceCard: null, nextDate: '2026-06-18', ...context },
    );
}

describe('planHero', () => {
    it.each([
        ['easy', 'easy'],
        ['long', 'steady'],
        ['tempo', 'steady'],
        ['interval', 'hard'],
    ])("paints a %s day in its effort's tone", (session_type, tone) => {
        expect(hero({ session_type })).toMatchObject({
            tone,
            eyebrow: 'thu, jun 18 · next up',
            figure: '8.0',
            unit: 'km',
        });
    });

    it('names today, and only the next session as next up', () => {
        expect(hero({ date: TODAY }, { nextDate: TODAY }).eyebrow).toBe(
            'wed, jun 17 · today',
        );
        expect(hero({ date: '2026-06-19' }).eyebrow).toBe('fri, jun 19');
    });

    it.each([
        ['done', { status: 'done' }],
        ['missed', { status: 'missed' }],
        ['partial', { status: 'partial' }],
        ['overreached', { status: 'overreached' }],
        ['ran hot', { status: 'overreached', ran_hot: true }],
        ['skipped', { skipped: true }],
    ] as const)('says %s in words', (word, overrides) => {
        expect(hero({ date: '2026-06-16', ...overrides }).eyebrow).toBe(
            `tue, jun 16 · ${word}`,
        );
    });

    it('gives a word or a goal time no unit', () => {
        expect(hero({ session_type: 'rest', distance_km: 0 }).unit).toBe(
            undefined,
        );
        expect(hero({ skipped: true }).unit).toBe(undefined);
        expect(hero({ date: RACE.race_date }, { raceCard: RACE }).unit).toBe(
            undefined,
        );
    });

    it('says why today was eased in place of the session line', () => {
        const voice = 'hard sessions have landed close together.';
        const eased_from = { session_type: 'tempo', distance_km: null, voice };

        expect(
            hero({ date: TODAY, session_type: 'rest', eased_from }).voice,
        ).toBe(voice);
        expect(hero({ date: '2026-06-18', eased_from }).voice).toBe(
            'slow enough to talk.',
        );
    });

    it('puts safety advice before any line about the session', () => {
        const advice_note = 'rest is the advice after the pain you reported.';

        expect(
            hero({ date: TODAY, session_type: 'interval', advice_note }).voice,
        ).toBe(advice_note);
    });

    it('shows a skipped day as rest, with what was planned', () => {
        expect(hero({ session_type: 'tempo', skipped: true })).toMatchObject({
            tone: 'rest',
            figure: 'rest',
            facts: ['tempo', '8.0 km planned'],
        });
    });

    it('keeps the short name of a skipped marathon race long', () => {
        expect(
            hero({
                session_type: 'long',
                skipped: true,
                race_long: { pace_kind: 'marathon', pace_source: 'goal' },
            }).facts[0],
        ).toBe('goal-pace long');
    });

    it('counts a day that has gone by as planned, not to run', () => {
        expect(
            hero({
                date: '2026-06-16',
                session_type: 'tempo',
                status: 'missed',
            }).facts,
        ).toContain('planned');
        expect(hero().facts).toContain('to run');
    });

    it('invites a move only while a missed day can still take one', () => {
        const missed = { date: '2026-06-16', status: 'missed' } as const;

        expect(
            hero({
                ...missed,
                actions: { move: true, skip: false, restore: false },
            }).voice,
        ).toBe('you can still move it.');
        expect(hero(missed).voice).toBe('not run, on to the next one.');
    });

    it('draws a rest day dark, and says when its session was made up', () => {
        const rest = { session_type: 'rest', distance_km: 0 };

        expect(hero(rest)).toMatchObject({
            tone: 'rest',
            figure: 'rest',
            voice: 'rest is part of the plan.',
        });
        expect(hero({ ...rest, made_up_on: '2026-06-19' }).voice).toBe(
            'made up on fri.',
        );
    });

    it('draws race day in lime with the goal time', () => {
        expect(
            hero(
                { date: '2026-06-21', session_type: 'race' },
                { raceCard: RACE },
            ),
        ).toMatchObject({ tone: 'race', figure: '60:00' });
    });

    it('closes a week with nothing left to run on today', () => {
        expect(hero({ date: TODAY }, { nextDate: null }).voice).toBe(
            'nothing left to run this week.',
        );
    });
});
