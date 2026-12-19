import { planDay } from '@/components/catalogue/fixtures';
import WeekChanges from '@/components/plan/WeekChanges';
import { type CatalogueEntry } from '@/lib/catalogue';

const DAYS = [
    planDay({
        id: 1,
        date: '2026-11-17',
        distance_km: 7,
        asked_km: 8,
    }),
    planDay({
        id: 2,
        date: '2026-11-19',
        dropped_from: { session_type: 'tempo', time_trial: false },
        override: {
            kind: 'weekly_drop',
            state: 'locked',
            blocker: '2 weeks before race week',
            reason: 'one less quality session.',
        },
    }),
    planDay({
        id: 3,
        date: '2026-11-21',
        session_type: 'long',
        budget_change: {
            label: 'work',
            from: '12 hard min',
            to: 'easy',
            why: "60 of this week's 60 hard min are spent or booked, so this one stays easy.",
        },
        override: {
            kind: 'budget_drop',
            state: 'offered',
            label: 'bring it back',
            reason: 'this week has 0 of its 60 hard minutes left.',
        },
    }),
];

const NEXT_WEEK = [
    {
        ...planDay({ id: 4, date: '2026-11-25', distance_km: 3.7 }),
        pending_drop: {
            session_type: 'interval',
            time_trial: true,
            why: "friday's long run went 18 min over your heart-rate cap",
            blocker: null,
        },
    },
];

export default {
    name: 'WeekChanges',
    description:
        'Every day the plan changed this week, as was → now with whether it can come back or the rule that locks it. Each row opens its day.',
    usage: `<WeekChanges days={days} onSelect={selectDate} />`,
    states: [
        {
            name: 'trim, locked drop, offered bring-back',
            render: () => <WeekChanges days={DAYS} onSelect={() => {}} />,
        },
        {
            name: 'next week, a time trial monday drops',
            render: () => <WeekChanges days={NEXT_WEEK} onSelect={() => {}} />,
        },
    ],
} satisfies CatalogueEntry;
