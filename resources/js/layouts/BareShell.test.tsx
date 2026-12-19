import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { DEMO_READ_ONLY_BLOCKED } from '@/components/ErrorBanner';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import { appLayout } from './appLayout';
import BareShell, { bareLayout } from './BareShell';

preloadIslands(nudgeDialog, () => import('@/components/DemoBlockedModal'));

describe('BareShell', () => {
    it('renders its children without any nav chrome', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
        });
        render(
            <BareShell>
                <p>only child</p>
            </BareShell>,
        );

        expect(screen.getByText('only child')).toBeInTheDocument();
        expect(screen.queryByText('Today')).not.toBeInTheDocument();
        expect(screen.queryByTestId('mobile-top-bar')).not.toBeInTheDocument();
    });

    it("wraps its children in the page's one main landmark, outside the error banner", () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            errors: { strava: 'Strava connect was denied.' },
        });
        render(
            <BareShell>
                <p>only child</p>
            </BareShell>,
        );

        const main = screen.getByRole('main');
        expect(screen.getAllByRole('main')).toHaveLength(1);
        expect(main).toContainElement(screen.getByText('only child'));
        expect(main).not.toContainElement(
            screen.getByText('Strava connect was denied.'),
        );
    });

    it('carries the error banner, since a connect denial lands on a bare screen', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            errors: { strava: 'Strava connect was denied.' },
        });
        render(<BareShell>content</BareShell>);

        expect(
            screen.getByText('Strava connect was denied.'),
        ).toBeInTheDocument();
    });

    it("opens the demo read-only modal when a demo user's onboarding submit is refused", async () => {
        setMockPage({
            auth: { user: makeUser({ is_demo: true }) },
            flash: {},
            demoLoginEnabled: false,
            errors: {
                demo: 'The demo account is read-only. Nothing here can be changed.',
            },
        });
        render(<BareShell>content</BareShell>);

        expect(await screen.findByRole('dialog')).toBeInTheDocument();
        expect(
            screen.getByText(DEMO_READ_ONLY_BLOCKED.title),
        ).toBeInTheDocument();
    });

    it('leaves the AI and Strava pipeline banners to AppShell', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            aiPaused: true,
            aiCatchingUp: true,
            stravaPaused: true,
            stravaZoneScopeMissing: true,
        });
        render(<BareShell>content</BareShell>);

        expect(
            screen.queryByText(/catching her breath/),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByText(/still reading through your runs/),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByText(/pull from Strava is paused/),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByText(/Strava only shares your HR zones/),
        ).not.toBeInTheDocument();
    });

    it('pads past the notch itself, since it has no top bar to do it', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
        });
        const { container } = render(<BareShell>content</BareShell>);

        expect(container.querySelector('.min-h-screen')).toHaveClass(
            'pt-[max(1rem,env(safe-area-inset-top))]',
        );
    });

    it('clears the notch sideways too, for landscape', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
        });
        const { container } = render(<BareShell>content</BareShell>);

        expect(container.querySelector('.min-h-screen')).toHaveClass(
            'pl-[env(safe-area-inset-left)]',
            'pr-[env(safe-area-inset-right)]',
        );
    });

    it('wraps the page in the bare shell via bareLayout', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
        });
        render(bareLayout(<p>login body</p>));

        expect(screen.getByText('login body')).toBeInTheDocument();
        expect(screen.queryByText('Today')).not.toBeInTheDocument();
    });

    // Inertia compares the layout by reference, so these must be distinct,
    // stable module-level constants.
    it('exposes a stable reference distinct from appLayout', () => {
        expect(bareLayout).toBe(bareLayout);
        expect(bareLayout).not.toBe(appLayout);
    });

    it('does not pull to refresh', () => {
        vi.mocked(router.reload).mockClear();
        setMockPage({ auth: { user: null } });
        render(
            <BareShell>
                <p>only child</p>
            </BareShell>,
        );
        const child = screen.getByText('only child');

        fireEvent.touchStart(child, {
            touches: [{ identifier: 1, clientX: 10, clientY: 100 }],
        });
        fireEvent.touchMove(child, {
            touches: [{ identifier: 1, clientX: 10, clientY: 220 }],
        });
        fireEvent.touchEnd(child, { changedTouches: [] });

        expect(router.reload).not.toHaveBeenCalled();
    });
});
