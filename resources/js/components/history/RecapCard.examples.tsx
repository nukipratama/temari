import { analysis } from '@/components/catalogue/fixtures';
import RecapCard from '@/components/history/RecapCard';
import Chip from '@/components/ui/Chip';
import { type CatalogueEntry } from '@/lib/catalogue';

const NO_POLLING: string[] = [];

export default {
    name: 'RecapCard',
    description:
        "Temari's recap of a week or a month: the period's chips, then the narration.",
    usage: `<RecapCard analysis={week.recap_analysis} fallback={week.fallback} chips={chips} />`,
    states: [
        {
            name: 'week, narrated',
            render: () => (
                <RecapCard
                    analysis={analysis()}
                    inertiaReloadProps={NO_POLLING}
                    chips={
                        <>
                            <Chip>4 runs</Chip>
                            <Chip tone="positive">holding</Chip>
                        </>
                    }
                />
            ),
        },
        {
            name: 'in-progress week, rule-based fallback',
            render: () => (
                <RecapCard
                    analysis={analysis({ status: 'pending', content: null })}
                    inertiaReloadProps={NO_POLLING}
                    awaitingSchedule
                    fallback="two runs in, both on the heavy side."
                />
            ),
        },
        {
            name: 'month, writing',
            render: () => (
                <RecapCard
                    size="month"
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
