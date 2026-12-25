import type { HeroRow } from '@/components/temari/EffortHero';
import type { MascotPose } from '@/components/temari/TemariMascot';
import type {
    RestDayEasePace,
    WeekPlan,
    WeekPlanDay,
    WeeklySnapshot,
} from '@/types/inertia';

import { type HeroTone, sessionTypeEffort } from '@/lib/effort';
import { formatPace, formatRaceTime } from '@/lib/pace';
import {
    briefLongLabel,
    judgedDayResult,
    SESSION_TYPE_LABEL,
    sessionHint,
    sessionLabel,
    sessionShape,
    targetLabel,
} from '@/lib/plan';

export interface TodayHero {
    tone: HeroTone;
    /** Shares of today's and this week's distance; null when there is none to fill. */
    day: number | null;
    week: number | null;
    pose: MascotPose;
    figure: string;
    unit?: string;
    facts: string[];
}

const km = (value: number): string => value.toFixed(1);

const distance = (value: number) => ({ figure: km(value), unit: 'km' });

const present = (parts: ReadonlyArray<string | null>): string[] =>
    parts.filter((part): part is string => part !== null);

function share(done: number, whole: number): number | null {
    return whole > 0 ? done / whole : null;
}

/** "easy day", "tempo day"; a long run or named work keeps its own name, shortened to fit. */
function heroSessionName(day: WeekPlanDay): string {
    const brief = briefLongLabel(day);
    if (brief !== null) {
        return brief;
    }
    const label = sessionLabel(day);
    const plain = label === SESSION_TYPE_LABEL[day.session_type];

    return plain && ['easy', 'tempo', 'interval'].includes(day.session_type)
        ? `${label} day`
        : label;
}

export function ranKm(day: WeekPlanDay): number | null {
    return day.actual_km !== null && day.actual_km > 0 ? day.actual_km : null;
}

type DayHero = Omit<TodayHero, 'week'>;

function raceHero(
    race: NonNullable<WeekPlan['race_today']>,
    ran: number | null,
): DayHero {
    const goal = race.goal_time_sec;
    const base = { tone: 'race', pose: 'blazing' } as const;

    if (ran !== null) {
        return {
            ...base,
            day: share(ran, race.distance_km),
            ...distance(ran),
            facts: present([
                race.name ?? 'race day',
                'run',
                goal === null ? null : `goal ${formatRaceTime(goal)}`,
            ]),
        };
    }

    return {
        ...base,
        day: 0,
        ...(goal === null
            ? distance(race.distance_km)
            : { figure: formatRaceTime(goal) }),
        facts: present([
            race.name,
            'race day',
            goal === null
                ? 'to race'
                : `${formatPace(goal / race.distance_km)}/km`,
        ]),
    };
}

function sessionHero(day: WeekPlanDay, unrun: string): DayHero {
    const ran = ranKm(day);
    const tone = sessionTypeEffort(day.session_type);

    if (day.session_type === 'rest') {
        return {
            tone,
            day: null,
            pose: 'sleepy',
            ...(ran === null
                ? { figure: 'rest', facts: [] }
                : { ...distance(ran), facts: ['rest day', 'run anyway'] }),
        };
    }

    const askedKm = day.prescribed_km ?? day.distance_km;
    const pace = day.ran_pace_sec_per_km;

    return {
        tone,
        day: share(ran ?? 0, askedKm),
        pose: day.status === 'done' ? 'blazing' : 'neutral',
        ...distance(ran ?? askedKm),
        facts: present(
            ran === null
                ? [
                      heroSessionName(day),
                      unrun,
                      targetLabel(day, { brief: true }),
                  ]
                : [
                      heroSessionName(day),
                      `of ${km(askedKm)}\u00a0km`,
                      pace === null ? null : `${formatPace(pace)}/km`,
                  ],
        ),
    };
}

/** One day of the plan as a hero: race day in lime, any other day by its session. */
export function dayHero(
    day: WeekPlanDay,
    race: WeekPlan['race_today'],
    unrun = 'to run',
): DayHero {
    return race === null ? sessionHero(day, unrun) : raceHero(race, ranKm(day));
}

/** What Home opens with today: the color, the rings, the one figure and what stands beside it. */
export function todayHero(
    weekPlan: WeekPlan | null,
    today: WeekPlanDay | null,
    snapshot: WeeklySnapshot | null,
): TodayHero {
    const weekKm = snapshot?.distance_km ?? 0;

    if (weekPlan === null) {
        const runs = snapshot?.runs ?? 0;
        return {
            tone: 'rest',
            day: null,
            week: null,
            pose: 'neutral',
            ...distance(weekKm),
            facts: [
                'this week',
                `${runs} ${runs === 1 ? 'run' : 'runs'}`,
                'no plan yet',
            ],
        };
    }

    const week = share(weekKm, weekPlan.planned_km_this_week);
    const weekFacts = [
        `${km(weekKm)} of ${km(weekPlan.planned_km_this_week)} km`,
        'this week',
    ];

    if (today === null) {
        return {
            tone: 'rest',
            day: null,
            week,
            pose: 'neutral',
            ...distance(weekKm),
            facts: ['this week', 'nothing planned today'],
        };
    }
    if (today.skipped && ranKm(today) === null) {
        return {
            tone: 'rest',
            day: null,
            week,
            pose: 'sleepy',
            figure: 'rest',
            facts: [
                `${briefLongLabel(today) ?? sessionLabel(today)} skipped`,
                ...weekFacts,
            ],
        };
    }

    const hero = dayHero(today, weekPlan.race_today);

    return {
        ...hero,
        week,
        facts: hero.figure === 'rest' ? weekFacts : hero.facts,
    };
}

/** Yesterday's missed session, while the plan can still move it. */
export function missedRow(weekPlan: WeekPlan | null): HeroRow | undefined {
    const missed = weekPlan?.days.find(
        (day) => day.date === weekPlan.missed_yesterday,
    );

    return missed === undefined
        ? undefined
        : {
              label: `missed: ${sessionLabel(missed)}, ${km(missed.prescribed_km ?? missed.distance_km)} km`,
              action: 'move it',
              href: `/plan?day=${missed.date}`,
          };
}

/** What the hero leaves out of today's session, one line each, for the opened view. */
export function sessionDetails(
    day: WeekPlanDay,
    restDayEasePace: RestDayEasePace | null,
): string[] {
    if (day.session_type === 'rest') {
        return restDayEasePace === null
            ? []
            : [
                  `your easy runs after a rest day go ${formatPace(restDayEasePace.deltaSecPerKm)}/km ${restDayEasePace.direction}.`,
              ];
    }

    const judged = judgedDayResult(day);
    if (judged !== null) {
        return [
            present([`asked ${km(judged.askedKm)} km`, judged.asked]).join(
                ' · ',
            ),
            present([`ran ${km(judged.ranKm)} km`, judged.ran]).join(' · '),
        ];
    }

    const target = targetLabel(day);

    return present([
        target === targetLabel(day, { brief: true }) ? null : target,
        sessionShape(day.segments),
        day.session_type === 'easy' ? null : day.purpose,
        sessionHint(day),
        day.prescription_why,
    ]);
}
