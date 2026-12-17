import WeekSizeLine from '@/components/plan/WeekSizeLine';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'WeekSizeLine',
    description:
        'Why the current week is the size it is, in one line that opens the numbers behind it. On Plan every week, on Home only when something changed.',
    usage: `<WeekSizeLine weekSize={weekSize} />`,
    states: [
        {
            name: 'held up by the 30-minute minimum',
            overlay: true,
            render: () => (
                <WeekSizeLine
                    weekSize={{
                        line: 'your easy runs sit at the 30-minute minimum, and that sets the size.',
                        facts: [
                            {
                                label: 'built on',
                                value: '8 km a week',
                                note: 'climbing back to the 20 km a week you ran before the break.',
                            },
                            {
                                label: 'shortest easy run',
                                value: '30 min',
                                note: 'about 3.7 km for you. easy runs never go under it, even when your level asks for less.',
                            },
                            {
                                label: 'longest run',
                                value: '6.2 km',
                                note: 'at most 10% past your longest of the last 30 days.',
                            },
                            {
                                label: 'to grow',
                                value: '10 km a week next',
                                note: 'after 3 weeks, if you run at least 75% of the plan.',
                            },
                        ],
                    }}
                />
            ),
        },
        {
            name: 'steady',
            overlay: true,
            render: () => (
                <WeekSizeLine
                    weekSize={{
                        line: 'a steady week, holding your level at 26 km.',
                        facts: [
                            {
                                label: 'built on',
                                value: '26 km a week',
                                note: 'your level, averaged over training and recovery weeks.',
                            },
                            {
                                label: 'to grow',
                                value: '3 steady weeks',
                                note: 'run a little more than planned each week and keep the easy runs easy.',
                            },
                        ],
                    }}
                />
            ),
        },
    ],
} satisfies CatalogueEntry;
