import PageHero from '@/components/ui/PageHero';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'PageHero',
    description:
        "A page's top fold: one serif headline in Temari's quote register.",
    usage: `<PageHero italic>
    tune it your way.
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
