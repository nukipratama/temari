import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { ActivityDetail } from '@/types/inertia';

import RunHero from './RunHero';

function detail(overrides: Partial<ActivityDetail> = {}): ActivityDetail {
    return {
        id: 11,
        activity_id: 99,
        name: 'Morning tempo',
        start_date_local: '2026-02-19T06:52:00',
        distance: 10420,
        elapsed_time: 2912,
        total_elevation_gain: 62,
        average_heartrate: 152,
        max_heartrate: 171,
        trimp_edwards: 118,
        ...overrides,
    };
}

function renderHero(
    overrides: Partial<Parameters<typeof RunHero>[0]> = {},
    detailOverrides: Partial<ActivityDetail> = {},
) {
    return render(
        <RunHero
            detail={detail(detailOverrides)}
            mood="blazing"
            duration="48:32"
            paceSec={279}
            hr={152}
            {...overrides}
        />,
    );
}

describe('RunHero', () => {
    it('heads the panel with the as-recorded date, the title and the mood', () => {
        renderHero();
        expect(
            screen.getByRole('heading', { name: 'Morning tempo' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText('19 feb 2026 · 06:52 · blazing'),
        ).toBeInTheDocument();
    });

    it('marks its header as the morph target for its run, unnamed until a transition starts', () => {
        renderHero();
        const header = screen
            .getByRole('heading', { name: 'Morning tempo' })
            .closest('header');
        expect(header?.dataset.runMorph).toBe('99');
        expect(header?.style.getPropertyValue('view-transition-name')).toBe('');
    });

    it('falls back to "run" when the activity has no name', () => {
        renderHero({}, { name: null });
        expect(
            screen.getByRole('heading', { name: 'run' }),
        ).toBeInTheDocument();
    });

    it('makes distance the one big number, with time, pace and heart rate beside it', () => {
        renderHero();

        expect(screen.getByText('10.4')).toHaveTextContent('10.4 km');
        expect(screen.getByText('10.4')).toHaveClass('type-hero');
        expect(
            screen.getAllByRole('listitem').map((li) => li.textContent),
        ).toEqual(['48:32', '4:39/km', '152 bpm']);
    });

    it('captions the ring with where the run happened, the region under the place', () => {
        const { container } = renderHero(
            {},
            {
                location_name:
                    'Gelora Bung Karno, Jakarta Pusat, DKI Jakarta, Indonesia',
            },
        );

        const place = screen.getByText('Gelora Bung Karno, Jakarta Pusat');
        expect(container.querySelector('[data-run-place]')).toContainElement(
            place,
        );
        expect(screen.getByText('DKI Jakarta, Indonesia')).toBeInTheDocument();

        const ring = container.querySelector('[data-ring]')!;
        const figure = container.querySelector('.type-hero')!;
        expect(
            ring.compareDocumentPosition(place) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(
            place.compareDocumentPosition(figure) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });

    it('draws no place for a run without one', () => {
        const { container } = renderHero({}, { location_name: null });

        expect(container.querySelector('[data-run-place]')).toBeNull();
    });

    it('leaves out what the run never recorded', () => {
        renderHero({ paceSec: null, hr: null });

        expect(
            screen.getAllByRole('listitem').map((li) => li.textContent),
        ).toEqual(['48:32']);
    });

    it.each([
        ['hard', 'hard'],
        [undefined, 'unknown'],
    ] as const)("paints the block in the run's effort (%s)", (effort, tone) => {
        const { container } = renderHero({}, { effort });

        expect(container.querySelector('section')).toHaveAttribute(
            'data-tone',
            tone,
        );
    });

    it('draws the kms of the run on the ring, and dots it while they are fetched', () => {
        const stream_summary = {
            per_km: [
                { km: 1, pace: '4:40' },
                { km: 2, pace: '4:38' },
            ],
            partial_split: { distance_m: 420, pace: '4:35' },
        };
        const { container, unmount } = renderHero({}, { stream_summary });
        expect(container.querySelectorAll('[data-km]')).toHaveLength(3);
        unmount();

        const waiting = renderHero({ awaitingDetail: true });
        expect(
            waiting.container.querySelector('[data-ring="waiting"]'),
        ).not.toBeNull();
    });

    it('hides the share button when the run has no card to share', () => {
        renderHero();
        expect(
            screen.queryByRole('button', { name: /Share/ }),
        ).not.toBeInTheDocument();
    });

    it('offers the share button', () => {
        const onShare = vi.fn();
        renderHero({ onShare });

        screen.getByRole('button', { name: /Share/ }).click();
        expect(onShare).toHaveBeenCalledOnce();
    });

    it('shows no bib stamp when the run holds no tracked record', () => {
        renderHero({ prBib: null });
        expect(screen.queryByText(/· PR ·/)).not.toBeInTheDocument();
    });

    it('shows the bib stamp on the run that first claims the animation', () => {
        renderHero({
            prBib: {
                label: '10K',
                value_sec: 3521,
                distance_m: null,
                record_key: '10km',
                animate: true,
            },
        });
        expect(screen.getByText('10K · PR · 58:41')).toBeInTheDocument();
    });

    it('still shows the bib stamp, statically, on a later view of the same record', () => {
        renderHero({
            prBib: {
                label: '10K',
                value_sec: 3521,
                distance_m: null,
                record_key: '10km',
                animate: false,
            },
        });
        expect(screen.getByText('10K · PR · 58:41')).toBeInTheDocument();
    });
});
