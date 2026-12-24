import type { DayCellDay } from '@/components/plan/DayCell';
import type { PastYouMatch } from '@/components/run/PastYouCard';
import type {
    PastYouComparison,
    PastYouTrend,
    StreamSummaryPerKm,
} from '@/types/inertia';

import { formatPace } from '@/lib/pace';

/** The easy run the page opens with, and the one from its past it is matched to. */
export const EASY_PAIR = {
    now: { km: 7, paceSec: 419, hr: 149, date: '2026-12-24' },
    past: { km: 7.1, paceSec: 448, hr: 152, date: '2026-08-05' },
    daysAgo: 141,
} as const;

/** The tempo run that went the other way. */
export const TEMPO_PAIR = {
    now: { km: 5, paceSec: 364, hr: 161, date: '2026-12-24' },
    past: { km: 5.2, paceSec: 350, hr: 158, date: '2026-10-22' },
    daysAgo: 63,
} as const;

const EASY_KM_PACES = [415, 417, 419, 420, 414, 423, 425];
const EASY_KM_GAPS = [-21, -26, -33, -30, -38, -27, -28];
const EASY_NET_GAP = EASY_KM_GAPS.reduce((sum, gap) => sum + gap, 0);

const quicker = (seconds: number): string =>
    `−${formatPace(Math.abs(seconds))}`;

export const EASY_SPLITS: StreamSummaryPerKm[] = EASY_KM_PACES.map(
    (pace, i) => ({
        km: i + 1,
        pace: formatPace(pace),
        avg_hr: 143 + 2 * i,
        avg_cadence_spm: 168,
    }),
);

export const EASY_HARD_MINUTES = {
    minutes: 0,
    hr_only_minutes: 0,
    easy_ceiling_sec_per_km: null,
    per_km: EASY_KM_PACES.map((pace, i) => ({
        km: i + 1,
        easy_sec: pace,
        high_hr_easy_pace_sec: 0,
        hard_sec: 0,
    })),
};

export const EASY_MATCH: PastYouMatch = {
    days_ago: EASY_PAIR.daysAgo,
    pace: {
        seconds_per_km: EASY_PAIR.past.paceSec - EASY_PAIR.now.paceSec,
        relation: 'faster',
    },
    time: { seconds: Math.abs(EASY_NET_GAP), relation: 'faster' },
    hr: { bpm: EASY_PAIR.past.hr - EASY_PAIR.now.hr, relation: 'lower' },
    direction: 'better',
    past_km: EASY_PAIR.past.km,
    past_activity_id: 0,
    past_name: null,
    effort: 'easy',
    duel: {
        gaps: EASY_KM_GAPS.map((gap, i) => ({
            km: i + 1,
            gap_sec: gap,
            label: quicker(gap),
        })),
        net_gap_sec: EASY_NET_GAP,
        net_label: quicker(EASY_NET_GAP),
        compared_km: EASY_KM_GAPS.length,
        footnote: null,
    },
};

const day = (
    date: string,
    session_type: string,
    distance_km: number,
    actual_km: number | null = null,
): DayCellDay => ({
    date,
    session_type,
    distance_km,
    prescribed_km: null,
    actual_km,
});

export const DEMO_TODAY = EASY_PAIR.now.date;

export const DEMO_WEEK: DayCellDay[] = [
    day('2026-12-21', 'rest', 0),
    day('2026-12-22', 'easy', 5.2, 5.2),
    day('2026-12-23', 'easy', 5, 5),
    day(DEMO_TODAY, 'easy', EASY_PAIR.now.km, EASY_PAIR.now.km),
    day('2026-12-25', 'rest', 0),
    day('2026-12-26', 'easy', 5),
    day('2026-12-27', 'long', 10.4),
];

function comparison(
    pastDate: string,
    direction: PastYouComparison['direction'],
    [nowPace, pastPace]: readonly [number, number],
    [nowHr, pastHr]: readonly [number, number],
): PastYouComparison {
    const run = { activity_id: 0, km: 7, elevation_gain_m: null } as const;

    return {
        direction,
        metric: 'ef',
        pace_relation: direction === 'flat' ? 'same' : 'faster',
        days_apart:
            (Date.parse(DEMO_TODAY) - Date.parse(pastDate)) / 86_400_000,
        similarity: 1,
        pace_delta_sec: pastPace - nowPace,
        hr_delta_bpm: nowHr - pastHr,
        current: {
            ...run,
            date: DEMO_TODAY,
            pace_sec_per_km: nowPace,
            average_heartrate: nowHr,
            ingest_state: 'detailed',
            effort: 'easy',
        },
        past: {
            ...run,
            date: pastDate,
            pace_sec_per_km: pastPace,
            average_heartrate: pastHr,
            ingest_state: 'detailed',
            effort: 'easy',
        },
    };
}

export const DEMO_TREND: PastYouTrend = {
    verdict: 'improving',
    window_days: 42,
    comparison_count: 4,
    comparisons: [
        comparison(
            EASY_PAIR.past.date,
            'better',
            [EASY_PAIR.now.paceSec, EASY_PAIR.past.paceSec],
            [EASY_PAIR.now.hr, EASY_PAIR.past.hr],
        ),
        comparison('2026-09-02', 'better', [424, 441], [148, 153]),
        comparison('2026-07-19', 'better', [417, 439], [147, 151]),
        comparison('2026-10-11', 'flat', [421, 423], [150, 150]),
    ],
    mean_pace_delta_sec: null,
    mean_hr_delta_bpm: null,
    fitness_delta_ctl: null,
    pace_consistency_now: null,
    pace_consistency_then: null,
    verdict_metric: 'ef',
    pace_relation: 'faster',
    hr_relation: 'lower',
};

export const DEMO_RECORDS = [
    { label: '5 km', value: '28:36', set: '20 sep' },
    { label: '10 km', value: '58:00', set: '20 dec' },
    { label: 'half', value: '2:10:41', set: '22 nov' },
    { label: 'marathon', value: '4:48:12', set: '22 mar' },
] as const;
