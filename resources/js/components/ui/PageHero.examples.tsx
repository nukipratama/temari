import PageHero from '@/components/ui/PageHero';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'PageHero',
    description:
        "An onboarding step's top fold: one serif headline in Temari's quote register.",
    usage: `<PageHero italic>
    got a race in mind?
</PageHero>`,
    states: [
        {
            name: 'default',
            render: () => <PageHero>the long one moves to sunday</PageHero>,
        },
        {
            name: 'voice register',
            render: () => (
                <PageHero italic>
                    every run
                    <br />
                    <em className="text-horizon-ink">has a story.</em>
                </PageHero>
            ),
        },
    ],
} satisfies CatalogueEntry;
