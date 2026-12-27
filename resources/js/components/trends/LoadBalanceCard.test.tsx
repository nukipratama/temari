import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { FitnessTrendPoint } from '@/components/trends/panels/FitnessPanel';
import type { FormStatus, TrainingLoad } from '@/types/inertia';

import LoadBalanceCard from './LoadBalanceCard';

const WINDOW = { start: '2026-05-08', end: '2026-05-14' };

function load(overrides: Partial<TrainingLoad> = {}): TrainingLoad {
    return {
        form: -18.5,
        form_status: 'fatigued',
        form_known_from: '2026-01-01',
        ctl_42d: 42.8,
        atl_7d: 61.3,
        weekly_trimp: 246,
        weekly_trimp_range: { low: 200, high: 300 },
        monotony: 1.9,
        monotony_range: { low: 1.4, high: 2.2 },
        strain: 467,
        strain_range: { low: 350, high: 550 },
        ...overrides,
    };
}

function days(statuses: (FormStatus | null)[]): FitnessTrendPoint[] {
    return statuses.map((form_status, i) => ({
        date: new Date(Date.UTC(2026, 0, 1 + i)).toISOString().slice(0, 10),
        ctl: 40,
        atl: 40,
        form_status,
    }));
}

function open() {
    fireEvent.click(screen.getByRole('button', { name: /load balance/ }));
}

describe('LoadBalanceCard', () => {
    it('states the balance in one word and what it means, with the numbers behind a tap', () => {
        render(<LoadBalanceCard load={load()} window={WINDOW} trend={[]} />);

        expect(screen.getByText('load balance: heavy')).toBeInTheDocument();
        expect(
            screen.getByText(/above your longer-term load/),
        ).toBeInTheDocument();
        expect(screen.queryByText('246')).not.toBeInTheDocument();

        open();

        expect(screen.getByText('-18.5')).toBeInTheDocument();
        expect(
            screen.getByText('last 7 days · 8–14 may 2026'),
        ).toBeInTheDocument();
    });

    it.each([
        ['2026-05-14', '2026-05-14', 'last 7 days · 14 may 2026'],
        ['2026-04-28', '2026-05-04', 'last 7 days · 28 apr–4 may 2026'],
        ['2026-12-28', '2027-01-03', 'last 7 days · 28 dec 2026–3 jan 2027'],
    ])('names the window from %s to %s once', (start, end, label) => {
        render(
            <LoadBalanceCard
                load={load()}
                window={{ start, end }}
                trend={[]}
            />,
        );
        open();

        expect(screen.getByText(label)).toBeInTheDocument();
    });

    it('states load, sameness and total cost, each with a plain label and its own normal-range meaning line', () => {
        render(<LoadBalanceCard load={load()} window={WINDOW} trend={[]} />);
        open();

        expect(screen.getByText('load')).toBeInTheDocument();
        expect(screen.getByText('246')).toBeInTheDocument();
        expect(screen.getByText('sameness')).toBeInTheDocument();
        expect(screen.getByText('1.9')).toBeInTheDocument();
        expect(screen.getByText('total cost')).toBeInTheDocument();
        expect(screen.getByText('467')).toBeInTheDocument();
        expect(
            screen.getByText('steady for you: 200 to 300.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('steady for you: 1.4 to 2.2.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('steady for you: 350 to 550.'),
        ).toBeInTheDocument();
    });

    it('shares one label row across the three cost tiles so the values share one top', () => {
        render(<LoadBalanceCard load={load()} window={WINDOW} trend={[]} />);
        open();

        for (const label of ['load', 'sameness', 'total cost']) {
            const element = screen.getByText(label);
            const tile = element.closest('.grid-rows-subgrid');

            expect(element).not.toHaveClass('min-h-[2lh]');
            expect(tile).toHaveClass('row-span-3', 'grid', 'gap-y-0');
            expect(tile).toContainElement(element);
        }
    });

    it.each([
        ['with a normal range', {}],
        [
            'without a normal range',
            {
                weekly_trimp_range: null,
                monotony_range: null,
                strain_range: null,
            },
        ],
    ])(
        'never opens a tile description with its own number, %s',
        (_, overrides) => {
            render(
                <LoadBalanceCard
                    load={load(overrides)}
                    window={WINDOW}
                    trend={[]}
                />,
            );
            open();

            for (const value of ['246', '1.9', '467']) {
                expect(
                    screen.queryByText(
                        new RegExp(`^${value.replace('.', '\\.')}\\s`),
                    ),
                ).not.toBeInTheDocument();
            }
        },
    );

    it("falls back to a plain gloss for each of the three when there's no baseline range yet", () => {
        render(
            <LoadBalanceCard
                load={load({
                    weekly_trimp_range: null,
                    monotony_range: null,
                    strain_range: null,
                })}
                window={WINDOW}
                trend={[]}
            />,
        );
        open();

        expect(
            screen.getByText(
                'heart rate and time, added up over your last 7 days.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                "how varied your training's been over your last 7 days.",
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                "the week's effort multiplied by how varied it was, over your last 7 days.",
            ),
        ).toBeInTheDocument();
    });

    it('colors the last three months by state, one run per stretch, and names each state', () => {
        render(
            <LoadBalanceCard
                load={load()}
                window={WINDOW}
                trend={days([
                    ...Array<FormStatus>(20).fill('overreaching'),
                    ...Array<null>(30).fill(null),
                    ...Array<FormStatus>(30).fill('fresh'),
                    ...Array<FormStatus>(30).fill('optimal'),
                ])}
            />,
        );
        open();

        const strip = screen
            .getByText('your last 3 months')
            .parentElement!.querySelector('[aria-hidden]')!;
        expect(strip.children).toHaveLength(3);
        expect(
            screen.getAllByRole('listitem').map((item) => item.textContent),
        ).toEqual(['still learning your load', 'fresh', 'steady']);
    });

    it('says there is not enough history when load is null', () => {
        render(<LoadBalanceCard load={null} window={WINDOW} trend={[]} />);

        expect(
            screen.getByText(/not enough training history yet/),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it.each([
        ['2026-05-26', 'still learning your load · 12 days to go'],
        ['2026-05-15', 'still learning your load · 1 day to go'],
    ])(
        'shows learning and the days left before %s, with no verdict',
        (knownFrom, line) => {
            render(
                <LoadBalanceCard
                    load={load({
                        form_status: null,
                        form_known_from: knownFrom,
                    })}
                    window={WINDOW}
                    trend={[]}
                />,
            );
            open();

            expect(
                screen.getByText('load balance: learning'),
            ).toBeInTheDocument();
            expect(screen.getByText(line)).toBeInTheDocument();
            expect(screen.queryByText('-18.5')).not.toBeInTheDocument();
        },
    );

    describe('holding the long-term load', () => {
        const falling = days(Array<FormStatus>(60).fill('fresh')).map(
            (day, i) => ({ ...day, ctl: 100 - i }),
        );

        it('names the load and its distance from the peak, with the line behind a tap', () => {
            render(
                <LoadBalanceCard
                    load={load({ form: 12.4, form_status: 'fresh' })}
                    window={WINDOW}
                    trend={falling}
                    withLongTerm
                />,
            );

            expect(
                screen.getByText('training load 41: fresh'),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    '59 below your jan 1 peak, with recent load lighter than your longer-term load.',
                ),
            ).toBeInTheDocument();
            expect(screen.queryByRole('img')).not.toBeInTheDocument();

            fireEvent.click(
                screen.getByRole('button', { name: /training load/ }),
            );

            expect(
                screen.getByRole('img', { name: /Long-term load over/ }),
            ).toBeInTheDocument();
        });

        it.each([
            ['heavy, below the peak', 'fatigued', falling],
            ['fresh, on the peak', 'fresh', days(['fresh', 'fresh'])],
        ] as const)('keeps the plain meaning when %s', (_, status, trend) => {
            render(
                <LoadBalanceCard
                    load={load({ form_status: status })}
                    window={WINDOW}
                    trend={trend}
                    withLongTerm
                />,
            );

            expect(
                screen.getByText(/your longer-term load/),
            ).toBeInTheDocument();
            expect(screen.queryByText(/peak/)).not.toBeInTheDocument();
        });
    });
});
