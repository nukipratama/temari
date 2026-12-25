import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import ProfileHero from './ProfileHero';

const STATS = {
    total_runs: 81,
    total_km: 544.6,
    longest_run_km: 42.64,
    has_activity: true,
};

function renderHero(
    overrides: Partial<Parameters<typeof ProfileHero>[0]> = {},
) {
    return render(
        <ProfileHero
            name="Ada"
            firstRunAt="2026-06-12"
            stats={STATS}
            timeInZone={null}
            {...overrides}
        />,
    );
}

function ringParts(container: HTMLElement) {
    return [...container.querySelectorAll('[data-part]')].map((part) =>
        part.getAttribute('data-part'),
    );
}

describe('ProfileHero', () => {
    it('leads with the all-time distance, the runs and the longest of them', () => {
        renderHero();

        expect(
            screen.getByRole('heading', { level: 1, name: 'Ada' }),
        ).toBeInTheDocument();
        expect(screen.getByText('running since jun 2026')).toBeInTheDocument();
        expect(screen.getByText('545')).toHaveTextContent('545 km');
        expect(
            screen.getAllByRole('listitem').map((fact) => fact.textContent),
        ).toEqual(['81 runs', 'longest', '42.6 km']);
    });

    it('counts one run as one run', () => {
        renderHero({ stats: { ...STATS, total_runs: 1 } });

        expect(screen.getByText('1 run')).toBeInTheDocument();
    });

    it('rings Temari with the zones the training time went to', () => {
        const { container } = renderHero({
            timeInZone: { Z1: 30, Z2: 65, Z3: 4.6, Z4: 0.4, Z5: 0 },
        });

        expect(ringParts(container)).toEqual(['Z1', 'Z2', 'Z3', 'Z4']);
    });

    it.each([
        ['without heart rate data', null],
        ['while the zones load', undefined],
    ])('keeps a dotted ring %s', (_, timeInZone) => {
        const { container } = renderHero({ timeInZone });

        expect(container.querySelector('[data-ring="dotted"]')).not.toBeNull();
        expect(ringParts(container)).toEqual([]);
        expect(screen.getByText('545')).toBeInTheDocument();
    });

    it('says what fills the page before the first run, with no zeros', () => {
        const { container } = renderHero({
            firstRunAt: null,
            stats: {
                total_runs: 0,
                total_km: 0,
                longest_run_km: 0,
                has_activity: false,
            },
        });

        expect(
            screen.getByText(/no runs yet\. sync your first one/),
        ).toBeInTheDocument();
        expect(screen.queryByText(/running since/)).not.toBeInTheDocument();
        expect(screen.queryByText('0')).not.toBeInTheDocument();
        expect(
            container.querySelector('[data-mascot="sleepy"]'),
        ).not.toBeNull();
    });

    it('renders a caller-supplied action', () => {
        renderHero({ action: <button type="button">reconnect</button> });

        expect(
            screen.getByRole('button', { name: 'reconnect' }),
        ).toBeInTheDocument();
    });
});
