import type { CatalogueEntry } from '@/lib/catalogue';

import MonoDigits from '@/components/ui/MonoDigits';

export default {
    name: 'MonoDigits',
    description:
        'Sets every number inside a sans label in JetBrains Mono with tabular figures, so a digit is mono wherever it appears. Eyebrow does it for its own sentence-case labels.',
    usage: `<span className="text-eyebrow-micro">
    <MonoDigits>Season · week 4 of 13</MonoDigits>
</span>`,
    states: [
        {
            name: 'default',
            render: () => (
                <span className="text-eyebrow-micro text-text-2">
                    <MonoDigits>Season · week 4 of 13</MonoDigits>
                </span>
            ),
        },
        {
            name: 'zone',
            render: () => (
                <span className="text-eyebrow-micro text-text-2">
                    <MonoDigits>Z2 · easy 100%</MonoDigits>
                </span>
            ),
        },
    ],
} satisfies CatalogueEntry;
