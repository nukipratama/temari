import EmptyPanel from '@/components/ui/EmptyPanel';
import PillButton from '@/components/ui/PillButton';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'EmptyPanel',
    description:
        'The empty state: an empty-tone card with a title, and an optional body and action.',
    usage: `<EmptyPanel title="no runs yet" body="your first one lands here." />`,
    states: [
        {
            name: 'title only',
            render: () => <EmptyPanel title="nothing this month" />,
        },
        {
            name: 'with body',
            render: () => (
                <EmptyPanel
                    title="no runs yet"
                    body="sync Strava and your first one lands here."
                />
            ),
        },
        {
            name: 'with action',
            render: () => (
                <EmptyPanel
                    title="no plan yet"
                    body="set a race and temari builds the weeks."
                    action={
                        <PillButton tone="outline" size="sm" className="mt-3">
                            set a race
                        </PillButton>
                    }
                />
            ),
        },
    ],
} satisfies CatalogueEntry;
