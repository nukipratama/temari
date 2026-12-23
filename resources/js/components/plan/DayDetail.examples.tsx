import type { EditablePlanDay, PlanDay } from '@/lib/plan';

import { editablePlanDay } from '@/components/catalogue/fixtures';
import DayDetail from '@/components/plan/DayDetail';
import { type CatalogueEntry } from '@/lib/catalogue';

const dropped = (override: PlanDay['override']) =>
    editablePlanDay({
        date: '2026-11-19',
        distance_km: 8,
        asked_km: 8,
        dropped_from: { session_type: 'tempo', time_trial: false },
        override,
    });

function Panel({ day }: Readonly<{ day: EditablePlanDay }>) {
    return (
        <div className="max-w-sm">
            <DayDetail day={day} />
        </div>
    );
}

const REASON =
    'your easy runs ran past their heart-rate cap, so this week carries one less quality session.';

export default {
    name: 'DayDetail',
    description:
        'Everything behind a day\'s "full session": how it went, was → now with one line of why, what the session is for, its shape and its runs. The edits themselves sit in the hero.',
    usage: `<DayDetail day={day} />`,
    states: [
        {
            name: 'dropped, can bring back',
            render: () => (
                <Panel
                    day={dropped({
                        kind: 'weekly_drop',
                        state: 'offered',
                        label: "bring back thursday's tempo",
                        reason: REASON,
                    })}
                />
            ),
        },
        {
            name: 'dropped, locked near the race',
            render: () => (
                <Panel
                    day={dropped({
                        kind: 'weekly_drop',
                        state: 'locked',
                        blocker: '2 weeks before race week',
                        reason: `${REASON} the weeks closest to a race stay as the plan set them.`,
                    })}
                />
            ),
        },
        {
            name: 'dropped, day passed',
            render: () => <Panel day={dropped(null)} />,
        },
        {
            name: 'next week, drop set',
            render: () => (
                <Panel
                    day={editablePlanDay({
                        date: '2026-11-25',
                        distance_km: 3.7,
                        asked_km: 3.7,

                        pending_drop: {
                            session_type: 'interval',
                            time_trial: true,
                            why: "friday's long run went 18 min over your heart-rate cap",
                            blocker: null,
                        },
                    })}
                />
            ),
        },
        {
            name: 'next week, drop set near the race',
            render: () => (
                <Panel
                    day={editablePlanDay({
                        date: '2026-11-25',
                        distance_km: 3.7,
                        asked_km: 3.7,

                        pending_drop: {
                            session_type: 'interval',
                            time_trial: true,
                            why: "friday's long run went 18 min over your heart-rate cap",
                            blocker: 'race week',
                        },
                    })}
                />
            ),
        },
    ],
} satisfies CatalogueEntry;
