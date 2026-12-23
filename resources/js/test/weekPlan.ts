import type { WeekPlan, WeekPlanDay, WeeklySnapshot } from '@/types/inertia';

/** The Wednesday {@link makeWeekPlan}'s week is read on. */
export const TODAY = '2026-01-07';

export const WEEK_DATES = [
    '2026-01-05',
    '2026-01-06',
    TODAY,
    '2026-01-08',
    '2026-01-09',
    '2026-01-10',
    '2026-01-11',
];

export function makeDay(overrides: Partial<WeekPlanDay> = {}): WeekPlanDay {
    return {
        id: 1,
        date: TODAY,
        phase: 'build',
        session_type: 'easy',
        segments: [
            {
                key: 'main',
                minutes: 48,
                zone: 'Z2',
                pace_label: 'easy',
                km: 8,
                pace_sec_per_km: 360,
            },
        ],
        distance_km: 8,
        asked_km: 8,
        pinned: false,
        skipped: false,
        status: 'planned',
        compliance_score: null,
        ran_anyway: false,
        prescribed_km: null,
        prescription_why: null,
        budget_change: null,
        fall_off_tilt: null,
        goal_pace: null,
        stepping_stone: false,
        closes_at_goal_pace: false,
        fast_finish: null,
        race_long: null,
        time_trial: null,
        pacing: null,
        purpose: null,
        hr_cap_bpm: null,
        advice_note: null,
        eased_from: null,
        pace_eased_from: null,
        dropped_from: null,
        hard_day_why: null,
        credit_note: null,
        ran_hot: false,
        result_note: null,
        ran_pace_sec_per_km: null,
        ran_label: null,
        actual_km: null,
        credited_km: null,
        activities: [],
        override: null,
        ...overrides,
    };
}

export function makeRestDay(overrides: Partial<WeekPlanDay> = {}): WeekPlanDay {
    return makeDay({
        session_type: 'rest',
        distance_km: 0,
        asked_km: 0,
        segments: [],
        ...overrides,
    });
}

/** A tempo day: a warm-up into one 20 minute block. */
export function makeTempoDay(
    overrides: Partial<WeekPlanDay> = {},
): WeekPlanDay {
    return makeDay({
        session_type: 'tempo',
        segments: [
            {
                key: 'warmup',
                minutes: 15,
                zone: 'Z2',
                pace_label: 'easy',
                km: 2.2,
                pace_sec_per_km: 400,
            },
            {
                key: 'main',
                minutes: 20,
                zone: 'Z4',
                pace_label: 'threshold',
                km: 4,
                pace_sec_per_km: 300,
            },
        ],
        ...overrides,
    });
}

/** A week around one day; every other date holds a plain easy run. */
export function makeWeekPlan(
    today: Partial<WeekPlanDay> = {},
    overrides: Partial<WeekPlan> = {},
): WeekPlan {
    return {
        sessions_this_week: 5,
        phase: 'build',
        planned_km_this_week: 32,
        planned_km_eased_from: null,
        credited_this_week: 2,
        extra_this_week: 0,
        hard_budget: null,
        hard_bookings: [],
        missed_yesterday: null,
        race_today: null,
        days: WEEK_DATES.map((date, index) =>
            makeDay({ id: index + 1, date, ...(date === TODAY && today) }),
        ),
        ...overrides,
    };
}

export const weekSnapshot: WeeklySnapshot = {
    id: 1,
    user_id: 1,
    week_ending: '2026-01-11',
    runs: 3,
    distance_km: 16,
    weekly_trimp: 214,
    ctl_42d: 42,
    atl_7d: 44.5,
    form: -2.5,
    form_status: 'optimal',
    avg_decoupling: 3.2,
    avg_decoupling_v2: 3.2,
    monotony: 1.4,
    strain: 392,
};
