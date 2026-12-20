import { render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { ProfileRecord } from '@/components/profile/RecordsCard';

import { labelText } from '@/test/labelText';
import { makeUser, setMockDeferred, setMockPage } from '@/test/setup';

import Profile from './Profile';

const identity = {
    name: 'Ada Lovelace',
    avatar_url: null,
    first_run_at: '2024-08-12',
    member_since: '2024-08-12',
    strava_connected: true,
};

const records = [
    { category: '5km', value_sec: 1712, set_at: '2026-04-01' },
    { category: '10km', value_sec: null, set_at: null },
    { category: 'half_marathon', value_sec: null, set_at: null },
    { category: 'marathon', value_sec: null, set_at: null },
] satisfies ProfileRecord[];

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

        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText(/catching her breath/)).toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('renders the eyebrow and the editorial greeting with the first name', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText('Profile')).toBeInTheDocument();
        expect(screen.getByText('Ada,')).toBeInTheDocument();
        expect(screen.getByText('your story.')).toBeInTheDocument();
    });

    it('paints identity and lifetime stats while the deferred blocks skeleton', () => {
        setMockDeferred(['season', 'seasonWeeks', 'fitness', 'timeInZone']);

        const { container } = render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText('Ada,')).toBeInTheDocument();
        expect(screen.getByText('544.1')).toBeInTheDocument();
        expect(screen.queryByText('Season')).not.toBeInTheDocument();
        expect(container.querySelectorAll('.skeleton').length).toBeGreaterThan(
            0,
        );
    });

    it('falls back to "Runner," when no first name is available', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
        });

        render(
            <Profile
                mood="easy"
                identity={{ ...identity, name: '' }}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText('runner,')).toBeInTheDocument();
    });

    it('renders the lifetime stat tiles in the hero', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText('Total km')).toBeInTheDocument();
        expect(screen.getByText('544.1')).toBeInTheDocument();
        expect(screen.getByText('Total runs')).toBeInTheDocument();
        expect(screen.getByText('Longest run')).toBeInTheDocument();
        expect(screen.getByText('18.0')).toBeInTheDocument();
    });

    it('shows an empty state instead of zeros for a brand-new athlete with no activity', () => {
        render(
            <Profile
                mood="easy"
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
        expect(screen.queryByText('Total km')).not.toBeInTheDocument();
        expect(screen.queryByText('0.0')).not.toBeInTheDocument();
        expect(screen.queryByText('0.00')).not.toBeInTheDocument();
        expect(screen.queryByText('Records')).not.toBeInTheDocument();
    });

    it('renders the time-in-zone bar when the window has zone time', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
                timeInZone={{ Z1: 15, Z2: 60, Z3: 25 }}
            />,
        );

        expect(
            screen.getByText(labelText('Time in zone · last 12 weeks')),
        ).toBeInTheDocument();
        expect(screen.getByText(/Z2 · easy 60%/)).toBeInTheDocument();
    });

    it('omits the time-in-zone bar when no run recorded heart rate', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.queryByText(/Time in zone/)).not.toBeInTheDocument();
    });

    it('prompts for a race when none is active', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText('got a race coming up?')).toBeInTheDocument();
    });

    it('sits the race card in its own lane slot, so the lane divider never restyles its border or padding', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        const card = screen.getByText('got a race coming up?').closest('a')!;

        expect(card.parentElement).toHaveAttribute('data-slot', 'lane');
        expect(card.className).not.toMatch(/divide|dashed/);
    });

    it('shows the active race from the shared prop', () => {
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

        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText('Jakarta Half Marathon')).toBeInTheDocument();
    });

    it('points at Plan when there is no season', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText(/no season yet/)).toBeInTheDocument();
    });

    it('renders the season card when a season exists', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
                season={{
                    starts_at: '2026-06-12',
                    ends_at: '2026-09-04',
                    goals: [
                        {
                            id: 1,
                            title: 'Honor your rest days',
                            current: 6,
                            target: 12,
                            unit: 'days',
                            is_completed: false,
                        },
                    ],
                }}
                seasonWeeks={[
                    {
                        week_start: '2026-06-15',
                        phase: 'base',
                        zone: 'block',
                        type: 'current',
                        planned_km: 30,
                        actual_km: null,
                        sessions: 5,
                        adherence_pct: null,
                    },
                ]}
            />,
        );

        expect(
            screen.getByText('50% · Honor your rest days'),
        ).toBeInTheDocument();
    });

    it('shows the records card, its bests opening each record', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByRole('link', { name: 'see all' })).toHaveAttribute(
            'href',
            '/records',
        );
        expect(
            screen.getByRole('link', { name: /5 km\s*28:32/ }),
        ).toHaveAttribute('href', '/records/5km');
    });

    it('renders no VDOT, threshold or pace-target rail when fitness is absent', () => {
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.queryByText('VDOT')).not.toBeInTheDocument();
        expect(screen.queryByText('Threshold')).not.toBeInTheDocument();
        expect(screen.queryByText(/pace targets/)).not.toBeInTheDocument();
    });

    it('renders VDOT, threshold and the pace ladder when fitness is provided', async () => {
        render(
            <Profile
                mood="easy"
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
        expect(screen.getByText('Threshold')).toBeInTheDocument();
        expect(
            screen.getByText('Training · pace targets · per km'),
        ).toBeInTheDocument();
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

        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.queryByText(/reconnect/i)).not.toBeInTheDocument();
    });

    it('shows a persistent reconnect CTA when the Strava connection is revoked', () => {
        setMockPage({
            auth: { user: makeUser() },
            flash: {},
            demoLoginEnabled: false,
            stravaSync: { state: 'revoked', last_synced_at: null },
        });

        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(screen.getByText('reconnect').closest('a')).toHaveAttribute(
            'href',
            '/auth/strava/redirect?from=/profile',
        );
    });

    it('renders the profile voice quote when profileVoice is provided', () => {
        render(
            <Profile
                mood="easy"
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
        render(
            <Profile
                mood="easy"
                identity={identity}
                stats={stats}
                records={records}
            />,
        );

        expect(
            screen.queryByRole('link', { name: 'Settings' }),
        ).not.toBeInTheDocument();
    });
});
