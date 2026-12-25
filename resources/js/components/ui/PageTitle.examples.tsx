import PageTitle from '@/components/ui/PageTitle';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'PageTitle',
    description:
        "A pushed page's name. In the app it moves up into the top bar's row, beside the back chevron.",
    usage: `<PageTitle>settings</PageTitle>`,
    states: [
        {
            name: 'default',
            render: () => <PageTitle>settings</PageTitle>,
        },
    ],
} satisfies CatalogueEntry;
