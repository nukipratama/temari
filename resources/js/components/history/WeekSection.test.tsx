import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { AnalysisPayload, WeeklySnapshotWithRecap } from '@/types/inertia';

import { run } from '@/pages/Activities/runFixture';
import {
    type RunWithDetail,
    type WeekBucket,
} from '@/pages/Activities/weekBuckets';
import { makeUser, setMockPage } from '@/test/setup';

import WeekSection from './WeekSection';

vi.mock('@/components/run/RunListRow', () => ({
    default: ({ detail }: { detail: { name: string } }) => (
        <div data-testid="run-row">{detail.name}</div>
    ),
}));

function recapAnalysis(
    overrides: Partial<AnalysisPayload> = {},
): AnalysisPayload {
    return {
        id: 1,
        status: 'done',
        content: 'Consistent week.',
        title: null,
        type: 'weekly_recap',
        subject_type: 'weekly_snapshot',
        subject_id: 7,
        discriminator: null,
        ...overrides,
    };
}

function bucket(runs: RunWithDetail[] = [run(101, 'Morning')]): WeekBucket {
    return {
        weekStart: '2026-05-18',
        weekEnding: '2026-05-24',
        label: 'may 18–24',
        runs,
        totalKm: runs.length * 5,
    };
}

function snapshot(
    overrides: Partial<WeeklySnapshotWithRecap> = {},
): WeeklySnapshotWithRecap {
    return {
        id: 7,
        user_id: 1,
        week_ending: '2026-05-24',
        distance_km: 35.5,
        runs: 4,
        weekly_trimp: 320,
        atl_7d: 44.5,
        ctl_42d: 42,
        form: -2.5,
        form_status: 'optimal',
        avg_decoupling: 3.2,
        avg_decoupling_v2: 3.2,
        monotony: 1.2,
        strain: 384,
        is_current_week: false,
        is_chain_head: true,
        recap_analysis: recapAnalysis(),
        ...overrides,
    };
}

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser({ name: 'Ada', first_name: 'Ada' }) },
        flash: {},
        demoLoginEnabled: false,
        stravaSync: { state: 'ready', last_synced_at: '2026-01-01' },
    });
});

const openRecap = () =>
    fireEvent.click(screen.getByRole('button', { name: /^how the week/ }));

describe('WeekSection', () => {
    it('totals the runs themselves when the week has no snapshot, and offers no recap', () => {
        render(
            <WeekSection
                bucket={bucket([run(101, 'Morning'), run(102, 'Evening')])}
                snapshot={null}
            />,
        );

        expect(
            screen.getByRole('heading', { level: 2, name: 'may 18–24' }),
        ).toBeInTheDocument();
        expect(screen.getByText('10.0 km · 2 runs')).toBeInTheDocument();
        expect(screen.getAllByTestId('run-row')).toHaveLength(2);
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('reads a closed week from its snapshot, since the page may hold only some of its runs', () => {
        render(<WeekSection bucket={bucket()} snapshot={snapshot()} />);

        expect(screen.getByText('35.5 km · 4 runs')).toBeInTheDocument();
    });

    it('leaves the label and the totals to the hero when the hero holds this week', () => {
        render(<WeekSection bucket={bucket()} snapshot={snapshot()} inHero />);

        expect(screen.queryByText('may 18–24')).not.toBeInTheDocument();
        expect(screen.queryByText('35.5 km · 4 runs')).not.toBeInTheDocument();
        expect(screen.getByTestId('run-row')).toBeInTheDocument();
    });

    it('keeps the recap of a closed week behind a tap that says how the load sits', () => {
        render(<WeekSection bucket={bucket()} snapshot={snapshot()} />);

        expect(screen.queryByText('Consistent week.')).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', {
                name: 'how the week went load balance steady',
            }),
        ).toHaveAttribute('aria-expanded', 'false');

        openRecap();

        expect(screen.getByText('Consistent week.')).toBeVisible();
        expect(
            screen.getByRole('button', { name: 'drift' }),
        ).toBeInTheDocument();
    });

    it('opens the recap on arrival for a visitor sent to read it', () => {
        render(
            <WeekSection bucket={bucket()} snapshot={snapshot()} recapOpen />,
        );

        expect(screen.getByText('Consistent week.')).toBeVisible();
    });

    it('offers the running week no recap while there is nothing to read', () => {
        render(
            <WeekSection
                bucket={bucket()}
                snapshot={snapshot({
                    is_current_week: true,
                    recap_analysis: recapAnalysis({
                        status: 'pending',
                        content: null,
                    }),
                })}
            />,
        );

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('still raises a number past its alarm in the running week', () => {
        render(
            <WeekSection
                bucket={bucket()}
                snapshot={snapshot({
                    is_current_week: true,
                    avg_decoupling_v2: 13.4,
                    recap_analysis: recapAnalysis({
                        status: 'pending',
                        content: null,
                    }),
                })}
            />,
        );

        expect(
            screen.getByRole('button', {
                name: 'how the week is going drift 13.4% · load balance steady',
            }),
        ).toBeInTheDocument();
    });

    describe('a closed week whose narration is not written', () => {
        const pending = { status: 'pending', content: null } as const;

        it.each([
            [
                'its numbers',
                {},
                /^You ran 4x this week for 35.5 km\. Load balance -2\.5, steady\.$/,
            ],
            [
                'one lowercase sentence without a load',
                { form: null, form_status: null },
                'you ran 4x this week for 35.5 km.',
            ],
            [
                'a nudge without any numbers',
                {
                    runs: null,
                    distance_km: null,
                    form: null,
                    form_status: null,
                },
                'no data for this week yet, hang tight.',
            ],
        ])('falls back to %s', (_, overrides, text) => {
            render(
                <WeekSection
                    bucket={bucket()}
                    snapshot={snapshot({
                        ...overrides,
                        recap_analysis: recapAnalysis(pending),
                    })}
                />,
            );
            openRecap();

            expect(screen.getByText(text)).toBeInTheDocument();
        });
    });
});
