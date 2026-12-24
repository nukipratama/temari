import { editablePlanDay } from '@/components/catalogue/fixtures';
import WeekChanges from '@/components/plan/WeekChanges';
import { type CatalogueEntry } from '@/lib/catalogue';

const DAYS = [
    editablePlanDay({
        id: 1,
        date: '2026-11-17',
        distance_km: 7,
        asked_km: 8,
    }),
    editablePlanDay({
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
    editablePlanDay({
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

export default {
    name: 'WeekChanges',
    description:
        "The week's plan changes as one line that opens to each day's was → now, why, and its bring-back or the rule that locks it. Picking a day shows it in the hero.",
    usage: `<WeekChanges days={days} onSelect={selectDate} />`,
    states: [
        {
            name: 'trim, locked drop, offered bring-back',
            render: () => <WeekChanges days={DAYS} onSelect={() => {}} />,
        },
    ],
} satisfies CatalogueEntry;
