import type { EditablePlanDay, PlanDay } from '@/lib/plan';
import type {
    AnalysisPayload,
    AuthUser,
    PlannedSplit,
    SplitsByPosition,
    WeeklySnapshotWithRecap,
} from '@/types/inertia';

/** Subject ids no record has, so a control pressed in the catalogue reaches the server and is refused. */
const NO_SUBJECT = 0;

export const RUNNER: AuthUser = {
    id: NO_SUBJECT,
    name: 'Ada Lovelace',
    first_name: 'Ada',
    avatar_url: null,
    is_demo: false,
};

export const DEMO_RUNNER: AuthUser = { ...RUNNER, is_demo: true };

const NARRATION =
    "13.5 km this week, down from 23.6 last week. the last few days have been **heavy**, so I'm keeping today to an easy run, 30-40 minutes.";

export function analysis(
    overrides: Partial<AnalysisPayload> = {},
): AnalysisPayload {
    return {
        id: null,
        status: 'done',
        content: NARRATION,
        title: null,
        type: 'weekly_recap',
        subject_type: 'weekly_snapshot',
        subject_id: NO_SUBJECT,
        discriminator: null,
        generated_at: '2026-09-28T06:10:00+07:00',
        ...overrides,
    };
}

export function planDay(overrides: Partial<PlanDay> = {}): PlanDay {
    return {
        id: NO_SUBJECT,
        date: '2026-09-29',
        phase: 'base',
        session_type: 'easy',
        segments: [],
        distance_km: 6,
        asked_km: 6,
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

/** The same day as the Plan page ships it, with the edits it takes. */
export function editablePlanDay(
    overrides: Partial<EditablePlanDay> = {},
): EditablePlanDay {
    return {
        ...planDay(overrides),
        actions: { move: false, skip: false, restore: false },
        move_targets: [],
        move_warnings: {},
        made_up_on: null,
        pending_drop: null,
        ...overrides,
    };
}

export function weeklySnapshot(
    overrides: Partial<WeeklySnapshotWithRecap> = {},
): WeeklySnapshotWithRecap {
    return {
        id: NO_SUBJECT,
        user_id: NO_SUBJECT,
        week_ending: '2026-09-28',
        runs: 4,
        distance_km: 31.2,
        weekly_trimp: 212,
        ctl_42d: 38.4,
        atl_7d: 46.9,
        form: -8.4,
        form_status: 'fatigued',
        avg_decoupling: null,
        avg_decoupling_v2: 6.2,
        monotony: 1.2,
        strain: 254,
        is_current_week: false,
        is_chain_head: true,
        recap_analysis: analysis(),
        ...overrides,
    };
}

/** A 61:00 10K's km times at every pacing position, from `PlanRenderer::splitsByPosition(10000, 3660)`. */
const TEN_K_KM_SEC: Record<string, number[]> = {
    '-6': [376, 374, 371, 369, 367, 365, 363, 361, 358, 356],
    '-5': [374, 373, 370, 369, 367, 365, 363, 362, 359, 358],
    '-4': [373, 371, 369, 369, 366, 366, 363, 363, 361, 359],
    '-3': [371, 370, 369, 367, 367, 365, 365, 363, 362, 361],
    '-2': [369, 369, 368, 367, 366, 366, 365, 364, 363, 363],
    '-1': [368, 367, 367, 367, 366, 366, 365, 365, 365, 364],
    '0': [366, 366, 366, 366, 366, 366, 366, 366, 366, 366],
    '1': [364, 365, 365, 365, 366, 366, 367, 367, 367, 368],
    '2': [363, 363, 364, 365, 366, 366, 367, 368, 369, 369],
    '3': [361, 362, 363, 365, 365, 367, 367, 369, 370, 371],
    '4': [359, 361, 363, 363, 366, 366, 369, 369, 371, 373],
    '5': [358, 359, 362, 363, 365, 367, 369, 370, 373, 374],
    '6': [356, 358, 361, 363, 365, 367, 369, 371, 374, 376],
};

function kmSplits(times: readonly number[]): PlannedSplit[] {
    return times.map((time, index) => ({
        km: index + 1,
        distance_m: 1000,
        time_sec: time,
        pace_sec_per_km: time,
        pace_range: {
            fast_sec_per_km: Math.round(time * 0.98),
            slow_sec_per_km: Math.round(time * 1.02),
        },
    }));
}

export const TEN_K_PACING: SplitsByPosition = Object.fromEntries(
    Object.entries(TEN_K_KM_SEC).map(([position, times]) => [
        position,
        kmSplits(times),
    ]),
);
