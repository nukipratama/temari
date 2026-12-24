import { analysis, weeklySnapshot } from '@/components/catalogue/fixtures';
import RecapCard from '@/components/history/RecapCard';
import WeeklyStatLine from '@/components/history/WeeklyStatLine';
import { type CatalogueEntry } from '@/lib/catalogue';

const NO_POLLING: string[] = [];

export default {
    name: 'RecapCard',
    description:
        "Temari's recap of a week or a month as one row: a title and the week's load, with the numbers and the story behind a tap.",
    usage: `<RecapCard
    title="how the week went"
    detail={weekHeadline(week)}
    analysis={week.recap_analysis}
    inertiaReloadProps={['weeklySnapshots']}
    stats={<WeeklyStatLine snapshot={week} />}
/>`,
    states: [
        {
            name: 'week, closed',
            render: () => (
                <RecapCard
                    title="how the week went"
                    detail="load balance steady"
                    analysis={analysis()}
                    inertiaReloadProps={NO_POLLING}
                />
            ),
        },
        {
            name: 'week, open from a recap link',
            render: () => (
                <RecapCard
                    title="how the week went"
                    detail="load balance steady"
                    defaultOpen
                    analysis={analysis()}
                    inertiaReloadProps={NO_POLLING}
                    stats={<WeeklyStatLine snapshot={weeklySnapshot()} />}
                />
            ),
        },
        {
            name: 'month, writing',
            render: () => (
                <RecapCard
                    title="how the month went"
                    defaultOpen
                    analysis={analysis({
                        type: 'monthly_recap',
                        status: 'processing',
                        content: null,
                    })}
                    inertiaReloadProps={NO_POLLING}
                />
            ),
        },
    ],
} satisfies CatalogueEntry;
