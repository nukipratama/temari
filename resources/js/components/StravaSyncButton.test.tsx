import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import StravaSyncButton from './StravaSyncButton';
import { SYNC_DEMO_BLOCKED } from './SyncDemoBlockedModal';

preloadIslands(() => import('@/components/SyncDemoBlockedModal'), nudgeDialog);

describe('StravaSyncButton', () => {
    it('renders a connect link to the OAuth redirect when disconnected', () => {
        render(<StravaSyncButton state="disconnected" />);
        expect(screen.getByText('connect Strava').closest('a')).toHaveAttribute(
            'href',
            '/auth/strava/redirect',
        );
    });

    it('renders a reconnect link when revoked', () => {
        render(<StravaSyncButton state="revoked" />);
        expect(screen.getByText('reconnect').closest('a')).toHaveAttribute(
            'href',
            '/auth/strava/redirect',
        );
    });

    it('renders sync now as the outline pill, like the connect state', () => {
        render(<StravaSyncButton state="ready" />);
        const button = screen.getByRole('button', { name: 'sync now' });
        expect(button).toHaveClass('bg-card', 'border-border', 'text-text-2');
        expect(button).not.toHaveClass('bg-cream');
        expect(button).not.toHaveClass('border-cream-deep');
    });

    it.each([
        ['ready', 'sync now'],
        ['disconnected', 'connect Strava'],
    ] as const)('fills the %s pill in lime on a hero', (state, label) => {
        render(<StravaSyncButton state={state} tone="horizon" />);

        expect(screen.getByText(label).closest('a, button')).toHaveClass(
            'bg-horizon',
        );
    });

    it('posts to /strava/sync when ready and clicked', () => {
        vi.mocked(router.post).mockReset();
        render(<StravaSyncButton state="ready" />);
        fireEvent.click(screen.getByText('sync now'));
        expect(router.post).toHaveBeenCalledWith(
            '/strava/sync',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('disables the button and relabels while the sync request is in flight', () => {
        vi.mocked(router.post).mockImplementation((_url, _data, options) => {
            options?.onStart?.({} as never);
        });
        render(<StravaSyncButton state="ready" />);
        fireEvent.click(screen.getByText('sync now'));

        const button = screen.getByRole('button', { name: 'syncing…' });
        expect(button).toBeDisabled();
    });

    it('re-enables the button once the sync request finishes', () => {
        vi.mocked(router.post).mockImplementation((_url, _data, options) => {
            options?.onStart?.({} as never);
            options?.onFinish?.({} as never);
        });
        render(<StravaSyncButton state="ready" />);
        fireEvent.click(screen.getByText('sync now'));

        expect(
            screen.getByRole('button', { name: 'sync now' }),
        ).not.toBeDisabled();
    });

    it('hides the sync button while the Strava kill-switch is off', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            stravaPaused: true,
        });
        const { container } = render(<StravaSyncButton state="ready" />);
        expect(container).toBeEmptyDOMElement();
    });

    it('keeps the connect link while paused, since OAuth still completes', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            stravaPaused: true,
        });
        render(<StravaSyncButton state="disconnected" />);
        expect(screen.getByText('connect Strava').closest('a')).toHaveAttribute(
            'href',
            '/auth/strava/redirect',
        );
    });

    it('renders nothing while syncing', () => {
        const { container } = render(<StravaSyncButton state="syncing" />);
        expect(container).toBeEmptyDOMElement();
    });

    it('posts to /strava/sync as a retry when the last sync failed', () => {
        vi.mocked(router.post).mockReset();
        render(<StravaSyncButton state="failed" />);
        fireEvent.click(screen.getByText('sync now'));
        expect(router.post).toHaveBeenCalledWith(
            '/strava/sync',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('shows a demo visitor the demo-blocked modal instead of syncing', async () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) } });
        vi.mocked(router.post).mockReset();
        render(<StravaSyncButton state="ready" />);

        fireEvent.click(screen.getByText('sync now'));

        expect(
            await screen.findByText(SYNC_DEMO_BLOCKED.title),
        ).toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();
    });
});
