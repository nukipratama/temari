import type { ComponentProps } from 'react';

import Eyebrow from '@/components/ui/Eyebrow';
import { axesOf, type CatalogueEntry } from '@/lib/catalogue';
import { eyebrowVariantMap } from '@/lib/variants';

type EyebrowProps = ComponentProps<typeof Eyebrow>;

export default {
    name: 'Eyebrow',
    description:
        'The sans sentence-case label a section opens with. Section headings are eyebrows, never serif. kind="caption" is the mono caps data caption beside a figure.',
    usage: `<Eyebrow token="small" tone="ink-2" as="h2">
    This week
</Eyebrow>
<Eyebrow token="micro" tone="ink-3" kind="caption">
    Distance
</Eyebrow>`,
    states: [
        {
            name: 'default',
            render: () => (
                <Eyebrow token="small" tone="ink-2">
                    This week
                </Eyebrow>
            ),
        },
        {
            name: 'caption',
            render: () => (
                <Eyebrow token="micro" tone="ink-3" kind="caption">
                    Distance
                </Eyebrow>
            ),
        },
        {
            name: 'on sky',
            render: () => (
                <div className="rounded-md bg-sky pad-hero">
                    <Eyebrow token="hero" tone="horizon">
                        Running companion
                    </Eyebrow>
                </div>
            ),
        },
    ],
    matrix: {
        axes: axesOf(eyebrowVariantMap, ['tone', 'token']),
        omitted: {
            horizon: "the Login hero's sky only, see the on sky state",
        },
        render: ({ tone, token }) => (
            <Eyebrow
                tone={tone as EyebrowProps['tone']}
                token={token as EyebrowProps['token']}
            >
                {token}
            </Eyebrow>
        ),
    },
} satisfies CatalogueEntry;
