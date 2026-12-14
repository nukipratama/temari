import { usePoll } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { StravaSyncState } from '@/types/inertia';

import { setMockPage } from '@/test/setup';

import EmptyRunsState from './EmptyRunsState';

const HERO_COPY: Record<StravaSyncState, { headline: string; copy: string }> = {
    disconnected: {
        headline: 'connect Strava first',
        copy: 'I read your runs straight from Strava. Connect it first to get your first card going.',
    },
    revoked: {
        headline: 'Strava connection lost',
        copy: "Your Strava connection isn't active anymore. Reconnect so new runs can be read.",
    },
    syncing: {
        headline: 'your runs are being pulled from Strava',
        copy: "Hang tight, the moment your first run comes in, I'll read it and the card will show up.",
    },
    failed: {
        headline: "that sync didn't make it through",
        copy: "Something went wrong pulling your runs from Strava. Give it another sync and I'll try again.",
    },
    ready: {
        headline: 'no new runs found yet',
        copy: 'If you just finished a run, try syncing again so it gets picked up.',
    },
};

function renderWithState(state: StravaSyncState) {
    const start = vi.fn();
    const stop = vi.fn();
    vi.mocked(usePoll).mockReturnValue({ start, stop, polling: false });
    setMockPage({
        auth: { user: null },
        flash: {},
        demoLoginEnabled: false,
        stravaSync: { state, last_synced_at: null },
    });
    render(<EmptyRunsState />);
    return { start, stop };
}

function expectHeroContent(state: StravaSyncState) {
    const { headline, copy } = HERO_COPY[state];
    expect(screen.getByText(headline)).toBeInTheDocument();
    expect(screen.getByText(copy, { exact: false })).toBeInTheDocument();
}

function expectActionLinks() {
    expect(screen.getByText('While you wait')).toBeInTheDocument();

    const activities = screen.getByText('see your run recap').closest('a');
    expect(activities).toHaveAttribute('href', '/history');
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
        expectHeroContent('syncing');
        expectActionLinks();
    });

    it('does not start polling when disconnected', () => {
        const { start, stop } = renderWithState('disconnected');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectHeroContent('disconnected');
        expectActionLinks();
    });

    it('does not start polling when revoked, and shows the reconnect copy', () => {
        const { start, stop } = renderWithState('revoked');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectHeroContent('revoked');
        expectActionLinks();
    });

    it('stops polling once the sync reaches ready', () => {
        const { start, stop } = renderWithState('ready');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectHeroContent('ready');
        expectActionLinks();
    });

    it('stops polling and offers a retry once the sync has permanently failed', () => {
        const { start, stop } = renderWithState('failed');

        expect(start).not.toHaveBeenCalled();
        expect(stop).toHaveBeenCalled();
        expectHeroContent('failed');
        expect(
            screen.getByRole('button', { name: /sync now/i }),
        ).toBeInTheDocument();
        expectActionLinks();
    });

    it('labels the while-you-wait card with a plain eyebrow, no trailing line', () => {
        renderWithState('ready');

        expect(screen.getByText('While you wait')).toHaveClass(
            'text-eyebrow-small',
        );
        expect(document.querySelector('.h-px.flex-1')).toBeNull();
    });
});
