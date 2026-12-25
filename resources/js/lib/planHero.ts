import type { EditablePlanDay } from '@/lib/plan';
import type { PlanRaceCard } from '@/types/inertia';

import { type HeroTone } from '@/lib/effort';
import { formatKm, formatNaiveMonthDayId } from '@/lib/pace';
import {
    briefLongLabel,
    dayVerdict,
    safetyAdvice,
    sessionLabel,
    weekdayLabel,
} from '@/lib/plan';
import { dayHero, ranKm } from '@/lib/todayHero';

export interface PlanHero {
    tone: HeroTone;
    /** Which day it is and where it stands: "Thu, dec 24 · next up". */
    eyebrow: string;
    figure: string;
    unit?: string;
    facts: string[];
    voice: string | null;
}

interface PlanHeroContext {
    today: string;
    raceCard: PlanRaceCard | null;
    /** The day of the week's next session, when one is left. */
    nextDate: string | null;
}

const SESSION_VOICE: Record<string, string> = {
    easy: 'slow enough to talk.',
    long: 'start easy, stay easy.',
    tempo: 'warm up, then hold it steady.',
    interval: 'start slower than you want to.',
    race: 'start easy, finish strong.',
};

const VERDICT_VOICE: Record<string, string> = {
    done: 'just what it asked for.',
    partial: 'part of what it asked for.',
    overreached: 'well past what it asked for.',
    'ran hot': 'harder than it asked for.',
    skipped: "it won't be scored or count against your week.",
};

function restVoice(day: EditablePlanDay): string {
    if (day.made_up_on !== null) {
        return `made up on ${weekdayLabel(day.made_up_on)}.`;
    }

    return day.ran_anyway
        ? 'the plan asked for rest.'
        : 'rest is part of the plan.';
}

function dayVoice(day: EditablePlanDay, today: string): string | null {
    const verdict = dayVerdict(day);

    if (day.session_type === 'rest') {
        return restVoice(day);
    }
    if (verdict === 'missed') {
        return day.actions.move
            ? 'you can still move it.'
            : 'not run, on to the next one.';
    }
    if (verdict !== null) {
        return VERDICT_VOICE[verdict] ?? null;
    }
    if (day.date < today || ranKm(day) !== null) {
        return null;
    }
    if (day.time_trial !== null) {
        return 'warm up, then give it everything.';
    }

    return day.fast_finish !== null || day.race_long !== null
        ? 'save some for the hard part.'
        : (SESSION_VOICE[day.session_type] ?? null);
}

/** The day Plan is showing, as its hero: the same block Home draws, for any day of any week. */
export function planHero(
    day: EditablePlanDay,
    { today, raceCard, nextDate }: PlanHeroContext,
): PlanHero {
    const verdict = dayVerdict(day);
    const isToday = day.date === today;
    const race =
        raceCard?.race_date === day.date
            ? {
                  name: raceCard.name,
                  distance_km: raceCard.distance_m / 1000,
                  goal_time_sec: raceCard.goal_time_sec,
              }
            : null;
    const eyebrow = [
        `${weekdayLabel(day.date)}, ${formatNaiveMonthDayId(day.date)}`,
        isToday ? 'today' : null,
        verdict ?? (day.date === nextDate && !isToday ? 'next up' : null),
    ]
        .filter((part) => part !== null)
        .join(' · ');
    const voice =
        safetyAdvice(day, today) ??
        (isToday && nextDate === null
            ? 'nothing left to run this week.'
            : dayVoice(day, today));

    if (verdict === 'skipped' && ranKm(day) === null) {
        const askedKm = day.prescribed_km ?? day.distance_km;

        return {
            tone: 'rest',
            eyebrow,
            figure: 'rest',
            facts: [
                briefLongLabel(day) ?? sessionLabel(day),
                `${formatKm(askedKm * 1000, 1)} km planned`,
            ],
            voice: VERDICT_VOICE.skipped ?? null,
        };
    }

    const { tone, figure, unit, facts } = dayHero(
        day,
        race,
        day.date < today ? 'planned' : 'to run',
    );

    return { tone, eyebrow, figure, unit, facts, voice };
}
