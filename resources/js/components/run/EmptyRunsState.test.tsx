import { usePoll } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { StravaSyncState } from '@/types/inertia';

import { setMockPage } from '@/test/setup';

import EmptyRunsState from './EmptyRunsState';

const VOICE: Record<StravaSyncState, RegExp> = {
    disconnected: /^connect Strava first\./,
    revoked: /^your Strava connection isn't active anymore\./,
    syncing: /^your runs are on their way from Strava\./,
    failed: /^that sync didn't make it through\./,
    ready: /^no runs yet\./,
};

function renderWithState(state: StravaSyncState, reloadProps?: string[]) {
    const start = vi.fn();
    const stop = vi.fn();
    vi.mocked(usePoll).mockReturnValue({ start, stop, polling: false });
    setMockPage({
        auth: { user: null },
        flash: {},
        demoLoginEnabled: false,
        stravaSync: { state, last_synced_at: null },
    });
    render(<EmptyRunsState reloadProps={reloadProps} />);
    return { start, stop };
}

function expectVoice(state: StravaSyncState) {
    expect(screen.getByText(VOICE[state])).toHaveClass('type-voice');
}

describe('EmptyRunsState', () => {
    it('shows Temari thinking while a sync is in flight', () => {
        renderWithState('syncing');

        expect(document.querySelector('svg[data-mascot]')).toHaveAttribute(
            'data-mascot',
            'thinking',
        );
    });

    it('shows Temari dozing when no sync is running', () => {
        renderWithState('ready');

        expect(document.querySelector('svg[data-mascot]')).toHaveAttribute(
            'data-mascot',
            'sleepy',
        );
    });

    it('starts polling hasRuns + stravaSync while a sync is in flight', () => {
        const { start, stop } = renderWithState('syncing');

        expect(usePoll).toHaveBeenCalledWith(
            7000,
            { only: ['hasRuns', 'stravaSync'] },
            { autoStart: false },
        );
        expect(start).toHaveBeenCalled();
        expect(stop).not.toHaveBeenCalled();
        expectVoice('syncing');
    });

    it('polls the props of the page it stands in for', () => {
        renderWithState('syncing', ['runs', 'stravaSync']);

        expect(usePoll).toHaveBeenCalledWith(
            7000,
            { only: ['runs', 'stravaSync'] },
            { autoStart: false },
        );
    });

    it('does not start polling when disconnected', () => {
        const { start, stop } = renderWithState('disconnected');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectVoice('disconnected');
    });

    it('does not start polling when revoked, and shows the reconnect copy', () => {
        const { start, stop } = renderWithState('revoked');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectVoice('revoked');
    });

    it('stops polling once the sync reaches ready', () => {
        const { start, stop } = renderWithState('ready');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectVoice('ready');
    });

    it('stops polling and offers a retry once the sync has permanently failed', () => {
        const { start, stop } = renderWithState('failed');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectVoice('failed');
        expect(
            screen.getByRole('button', { name: /sync now/i }),
        ).toBeInTheDocument();
    });

    it.each([
        ['disconnected', 'link', 'connect Strava'],
        ['revoked', 'link', 'reconnect'],
        ['ready', 'button', 'sync now'],
    ] as const)('gives a %s runner the one next step', (state, role, name) => {
        renderWithState(state);

        expect(screen.getByRole(role, { name })).toHaveClass('bg-horizon');
    });

    it('offers nothing to press while a sync is in flight', () => {
        renderWithState('syncing');

        expect(screen.queryByRole('button')).toBeNull();
        expect(screen.queryByRole('link')).toBeNull();
    });
});
