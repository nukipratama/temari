import { render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { RaceDistanceRecord } from '@/lib/records';

import { makeUser, setMockDeferred, setMockPage } from '@/test/setup';

import Profile from './Profile';

const identity = {
    name: 'Ada Lovelace',
    first_run_at: '2024-08-12',
    member_since: '2024-08-12',
    strava_connected: true,
};

const records = [
    { category: '5km', value_sec: 1712, set_at: '2026-04-01' },
    { category: '10km', value_sec: null, set_at: null },
    { category: 'half_marathon', value_sec: null, set_at: null },
    { category: 'marathon', value_sec: null, set_at: null },
] satisfies RaceDistanceRecord[];

const stats = {
    total_runs: 63,
    total_km: 544.1,
    longest_run_km: 17.99,
    has_activity: true,
};

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
    });
});

describe('Profile', () => {
    it('shows the AI pause banner while generation is paused', () => {
        setMockPage({ auth: { user: makeUser() }, aiPaused: true });

        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(screen.getByText(/catching her breath/)).toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('opens on the athlete and their all-time distance', () => {
        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Ada' }),
        ).toBeInTheDocument();
        expect(screen.getByText('running since aug 2024')).toBeInTheDocument();
        expect(screen.getByText('544')).toBeInTheDocument();
        expect(screen.getByText('63 runs')).toBeInTheDocument();
        expect(screen.getByText('18.0 km')).toBeInTheDocument();
    });

    it('paints the hero while the deferred blocks skeleton', () => {
        setMockDeferred(['fitness', 'timeInZone']);

        const { container } = render(
            <Profile identity={identity} stats={stats} records={records} />,
        );

        expect(screen.getByText('544')).toBeInTheDocument();
        expect(screen.queryByText('your paces')).not.toBeInTheDocument();
        expect(container.querySelectorAll('.skeleton')).toHaveLength(2);
    });

    it('calls an athlete without a name "runner"', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
        });

        render(
            <Profile
                identity={{ ...identity, name: '' }}
                stats={stats}
                records={records}
            />,
        );

        expect(
            screen.getByRole('heading', { level: 1, name: 'runner' }),
        ).toBeInTheDocument();
    });

    it('shows an empty state instead of zeros for a brand-new athlete with no activity', () => {
        render(
            <Profile
                identity={{ ...identity, first_run_at: null }}
                stats={{
                    total_runs: 0,
                    total_km: 0,
                    longest_run_km: 0,
                    has_activity: false,
                }}
                records={records.map((record) => ({
                    ...record,
                    value_sec: null,
                    set_at: null,
                }))}
            />,
        );

        expect(
            screen.getByText(/no runs yet\. sync your first one/),
        ).toBeInTheDocument();
        expect(screen.queryByText('0')).not.toBeInTheDocument();
        expect(screen.queryByText('records')).not.toBeInTheDocument();
        expect(screen.queryByText(/heart rate/)).not.toBeInTheDocument();
    });

    it('rings the hero with the zones and lists the share of each', () => {
        const { container } = render(
            <Profile
                identity={identity}
                stats={stats}
                records={records}
                timeInZone={{ Z1: 15, Z2: 60, Z3: 25, Z4: 0, Z5: 0 }}
            />,
        );

        expect(container.querySelectorAll('[data-part]')).toHaveLength(3);
        expect(
            screen.getByText('time in each heart rate zone'),
        ).toBeInTheDocument();
        expect(screen.getByText('60%')).toBeInTheDocument();
    });

    it('still opens on the distance for an athlete who runs without heart rate', () => {
        const { container } = render(
            <Profile
                identity={identity}
                stats={stats}
                records={records}
                timeInZone={null}
            />,
        );

        expect(container.querySelector('[data-ring="dotted"]')).not.toBeNull();
        expect(screen.getByText('544')).toBeInTheDocument();
        expect(
            screen.getByText(/no heart rate in your last 12 weeks/),
        ).toBeInTheDocument();
    });

    it('leaves the race and the season to their own pages', () => {
        setMockPage({
            auth: { user: makeUser() },
            flash: {},
            demoLoginEnabled: false,
            activeRace: {
                id: 1,
                race_date: '2026-10-12',
                distance_m: 21_100,
                goal_time_sec: 6_300,
                name: 'Jakarta Half Marathon',
            },
        });

        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(screen.queryByText(/Jakarta Half/)).not.toBeInTheDocument();
        expect(screen.queryByText(/season/i)).not.toBeInTheDocument();
    });

    it('links to the records in one row', () => {
        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(screen.getByRole('link', { name: /records/ })).toHaveAttribute(
            'href',
            '/records',
        );
    });

    it('renders no paces or fitness estimate when fitness is absent', () => {
        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(screen.queryByText('fitness estimate')).not.toBeInTheDocument();
        expect(screen.queryByText('your paces')).not.toBeInTheDocument();
    });

    it('renders the paces and the fitness estimate when fitness is provided', async () => {
        render(
            <Profile
                identity={identity}
                stats={stats}
                records={records}
                fitness={{
                    vdot: 52.3,
                    quality_vdot: 52.3,
                    vdot_source: null,
                    threshold_pace_sec: 258,
                    threshold_confidence: 'high',
                    training_paces: {
                        easy: 330,
                        marathon: 285,
                        threshold: 258,
                        interval: 240,
                    },
                    week_sessions: [
                        {
                            weekday: 'mon',
                            session_type: 'tempo',
                            distance_km: 9.6,
                            is_today: false,
                        },
                    ],
                }}
            />,
        );

        expect(screen.getByText('VDOT')).toBeInTheDocument();
        await waitFor(() =>
            expect(screen.getByText('52.3')).toBeInTheDocument(),
        );
        expect(screen.getByText('threshold')).toBeInTheDocument();
        expect(screen.getByText('your paces')).toBeInTheDocument();
        expect(screen.getByText('easy')).toBeInTheDocument();
        expect(screen.getByText('interval')).toBeInTheDocument();
    });

    it('does not show a reconnect CTA when Strava is connected', () => {
        setMockPage({
            auth: { user: makeUser() },
            flash: {},
            demoLoginEnabled: false,
            stravaSync: {
                state: 'ready',
                last_synced_at: '2026-07-04T00:00:00Z',
            },
        });

        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(screen.queryByText(/reconnect/i)).not.toBeInTheDocument();
    });

    it('shows a persistent reconnect CTA when the Strava connection is revoked', () => {
        setMockPage({
            auth: { user: makeUser() },
            flash: {},
            demoLoginEnabled: false,
            stravaSync: { state: 'revoked', last_synced_at: null },
        });

        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(
            screen.getByRole('link', { name: 'reconnect Strava' }),
        ).toHaveAttribute('href', '/auth/strava/redirect?from=/profile');
    });

    it('renders the profile voice quote when profileVoice is provided', () => {
        render(
            <Profile
                identity={identity}
                stats={stats}
                records={records}
                profileVoice={{
                    id: 3,
                    status: 'done',
                    content: "You're getting more consistent every week.",
                    title: null,
                    type: 'profile_voice',
                    subject_type: 'profile_voice_user',
                    subject_id: 1,
                    discriminator: '2026-W21',
                }}
            />,
        );

        expect(
            screen.getByText(/getting more consistent every week/),
        ).toBeInTheDocument();
    });

    it('renders no in-page Settings row — the topbar gear replaces it', () => {
        render(<Profile identity={identity} stats={stats} records={records} />);

        expect(
            screen.queryByRole('link', { name: 'Settings' }),
        ).not.toBeInTheDocument();
    });
});
