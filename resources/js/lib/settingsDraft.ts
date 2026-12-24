import type { ThemePreference } from '@/hooks/useTheme';
import type { ExperienceLevel } from '@/types/generated';

export interface NotificationPrefs {
    /** Master switch over everything Temari sends, on every channel. */
    notifications_enabled: boolean;
    /** The morning briefing's own switch, under the master one. */
    briefing_push_enabled: boolean;
    /** Minutes since local midnight to send the briefing at; null sends it an hour before the usual run. */
    briefing_push_minute: number | null;
    /** Per-channel mutes: off means wired but silent, not disconnected. */
    telegram_enabled: boolean;
    push_enabled: boolean;
}

export interface TrainingPreferences {
    experience_level: ExperienceLevel | null;
    sessions_per_week: number | null;
    run_days: number[] | null;
    long_run_day: number | null;
}

export const ZONE_KEYS = ['Z1', 'Z2', 'Z3', 'Z4', 'Z5'] as const;
export type ZoneKey = (typeof ZONE_KEYS)[number];
export type ZoneBounds = Record<ZoneKey, number>;

/** `bounds` holds each zone's lower bound; its upper bound is the next zone's lower one. */
export interface ZoneValues {
    max_hr: number;
    resting_hr: number;
    bounds: ZoneBounds;
}

export interface SettingsValues {
    theme: ThemePreference;
    notifications: NotificationPrefs;
    training: TrainingPreferences;
    zones: ZoneValues;
}

export type SettingsGroup = keyof SettingsValues;
export type SettingsEdits = Partial<SettingsValues>;

export const PLAN_GROUPS: readonly SettingsGroup[] = ['training', 'zones'];

const Z5_SENTINEL_HI = 999;
const Z5_TOO_HIGH = `Z5 needs to start below ${Z5_SENTINEL_HI}`;
const BRIEFING_SLOT_MINUTES = 15;
const QUIET_HOURS_START_MINUTE = 22 * 60;
const MAX_HR_RANGE = [120, 220] as const;
const RESTING_HR_RANGE = [30, 90] as const;

/** One entry per setting the runner would count as one change. */
function settingsOf(values: SettingsValues): Record<SettingsGroup, unknown[]> {
    const { theme, notifications, training, zones } = values;

    return {
        theme: [theme],
        notifications: [
            notifications.notifications_enabled,
            notifications.briefing_push_enabled,
            notifications.briefing_push_minute,
            notifications.telegram_enabled,
            notifications.push_enabled,
        ],
        training: [
            training.experience_level,
            [
                training.sessions_per_week,
                (training.run_days ?? []).toSorted((a, b) => a - b),
                training.long_run_day,
            ],
        ],
        zones: [
            zones.max_hr,
            zones.resting_hr,
            ZONE_KEYS.map((key) => zones.bounds[key]),
        ],
    };
}

/** How many settings differ from what is saved, per group. */
export function changesByGroup(
    saved: SettingsValues,
    values: SettingsValues,
): Record<SettingsGroup, number> {
    const before = settingsOf(saved);
    const after = settingsOf(values);
    const count = (group: SettingsGroup) =>
        after[group].filter(
            (value, index) =>
                JSON.stringify(value) !== JSON.stringify(before[group][index]),
        ).length;

    return {
        theme: count('theme'),
        notifications: count('notifications'),
        training: count('training'),
        zones: count('zones'),
    };
}

/** Why the picked days do not fit the week yet, or null when they do. */
export function runDaysProblem(training: TrainingPreferences): string | null {
    const picked = training.run_days?.length ?? 0;
    const wanted = training.sessions_per_week;
    if (picked === 0 || picked === wanted) {
        return null;
    }
    if (wanted === null) {
        return 'pick how many times a week';
    }

    const off = Math.abs(wanted - picked);
    const days = off === 1 ? 'day' : 'days';

    return picked < wanted
        ? `pick ${off} more ${days} to match ${wanted}x a week`
        : `take ${off} ${days} away to match ${wanted}x a week`;
}

/** Asks for a long run among the picked days, since the plan ignores picked days without one. */
export function longRunProblem(training: TrainingPreferences): string | null {
    const { run_days: runDays, long_run_day: longRunDay } = training;
    if (!runDays?.length) {
        return null;
    }

    return longRunDay !== null && runDays.includes(longRunDay)
        ? null
        : 'pick the long run day';
}

export interface ZoneProblems {
    max_hr?: string;
    resting_hr?: string;
    bounds?: string;
    badBounds: ZoneKey[];
}

function rangeProblem(
    value: number,
    [lo, hi]: readonly [number, number],
): string | undefined {
    return value >= lo && value <= hi
        ? undefined
        : `needs to be ${lo} to ${hi}`;
}

export function zoneProblems(zones: ZoneValues): ZoneProblems {
    const badBounds = ZONE_KEYS.filter((key, index) => {
        const previous = ZONE_KEYS[index - 1];

        return previous === undefined
            ? !(zones.bounds[key] >= zones.resting_hr)
            : !(zones.bounds[key] > zones.bounds[previous]);
    });
    const z5TooHigh =
        badBounds.length === 0 && zones.bounds.Z5 >= Z5_SENTINEL_HI;

    return {
        max_hr: rangeProblem(zones.max_hr, MAX_HR_RANGE),
        resting_hr: rangeProblem(zones.resting_hr, RESTING_HR_RANGE),
        bounds:
            badBounds.length > 0
                ? 'each zone has to start above the one before it, and Z1 no lower than your resting HR'
                : z5TooHigh
                  ? Z5_TOO_HIGH
                  : undefined,
        badBounds: z5TooHigh ? ['Z5'] : badBounds,
    };
}

export function briefingTimeProblem(prefs: NotificationPrefs): string | null {
    return prefs.briefing_push_minute !== null &&
        prefs.briefing_push_minute >= QUIET_HOURS_START_MINUTE
        ? 'needs to be before 22:00'
        : null;
}

function zonesReason(zones: ZoneValues): string | null {
    const problems = zoneProblems(zones);
    if (problems.max_hr !== undefined) {
        return `max HR ${problems.max_hr}`;
    }
    if (problems.resting_hr !== undefined) {
        return `resting HR ${problems.resting_hr}`;
    }

    if (problems.bounds === undefined || problems.bounds === Z5_TOO_HIGH) {
        return problems.bounds ?? null;
    }

    return 'heart-rate zones need to go up in order';
}

/** What stops the changed groups from being saved, in the save bar's words; null when nothing does. */
export function saveProblem(
    values: SettingsValues,
    changes: Record<SettingsGroup, number>,
): string | null {
    const briefing = briefingTimeProblem(values.notifications);

    return (
        (changes.training > 0
            ? (runDaysProblem(values.training) ??
              longRunProblem(values.training))
            : null) ??
        (changes.zones > 0 ? zonesReason(values.zones) : null) ??
        (changes.notifications > 0 && briefing !== null
            ? `briefing time ${briefing}`
            : null)
    );
}

export function snapToSlot(minute: number | null): number | null {
    return minute === null ? null : minute - (minute % BRIEFING_SLOT_MINUTES);
}

/** The request that saves one group; the theme lives on the device and has none. */
export function saveRequest(
    group: Exclude<SettingsGroup, 'theme'>,
    values: SettingsValues,
) {
    if (group === 'notifications') {
        return {
            url: '/profile/notifications',
            data: {
                ...values.notifications,
                briefing_push_minute: snapToSlot(
                    values.notifications.briefing_push_minute,
                ),
            },
        };
    }
    if (group === 'training') {
        const { run_days: runDays } = values.training;

        return {
            url: '/settings/training-preferences',
            data: {
                ...values.training,
                run_days: runDays?.length ? runDays : null,
            },
        };
    }

    const { max_hr, resting_hr, bounds } = values.zones;

    return {
        url: '/settings/zones',
        data: {
            max_hr,
            resting_hr,
            zones: ZONE_KEYS.map((key, index) => {
                const next = ZONE_KEYS[index + 1];

                return {
                    lo: bounds[key],
                    hi: next === undefined ? Z5_SENTINEL_HI : bounds[next],
                };
            }),
        },
    };
}
