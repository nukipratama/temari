import FoldToggle from '@/components/temari/FoldToggle';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'FoldToggle',
    description:
        'The read more / show less toggle that opens folded text in place: leaf-ink, with a chevron that turns when open.',
    usage: `<FoldToggle expanded={open} onClick={toggle} controls={id} />`,
    states: [
        {
            name: 'folded',
            render: () => (
                <FoldToggle expanded={false} onClick={() => undefined} />
            ),
        },
        {
            name: 'expanded',
            render: () => <FoldToggle expanded onClick={() => undefined} />,
        },
        {
            name: 'custom labels',
            render: () => (
                <FoldToggle
                    expanded={false}
                    onClick={() => undefined}
                    more="details"
                    less="hide details"
                />
            ),
        },
    ],
} satisfies CatalogueEntry;
