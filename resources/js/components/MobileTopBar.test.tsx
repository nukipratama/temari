import type { GlobalEvent, PendingVisit } from '@inertiajs/core';

import { router } from '@inertiajs/react';
import { act, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { writeContextualOrigin } from '@/lib/navigationMemory';
import { showPending, trackTabVisits } from '@/lib/pendingTab';
import { startPushStack } from '@/lib/pushStack';
import { makeUser, setMockPage } from '@/test/setup';

import MobileTopBar from './MobileTopBar';

vi.mock('@/lib/navigationMemory', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/navigationMemory')>()),
    readContextualOrigin: () => null,
}));

beforeEach(() => {
    window.sessionStorage.clear();
});

afterEach(() => {
    window.scrollY = 0;
    window.sessionStorage.clear();
});

describe('MobileTopBar', () => {
    it('renders the brand mark link to home', () => {
        render(<MobileTopBar />);
        expect(screen.getByLabelText('Home')).toHaveAttribute('href', '/');
    });

    it.each([
        ['Runs/Show', '/history', 'History'],
        ['Inbox', '/', 'Today'],
        ['Profile', '/', 'Today'],
        ['Settings/Index', '/profile', 'Profile'],
        ['Race', '/plan', 'Plan'],
        ['Collection/Accessories', '/', 'Today'],
    ])(
        'replaces the brand mark with a back button on %s',
        (component, href, label) => {
            setMockPage({}, '/x', component);
            render(<MobileTopBar />);

            const back = screen.getByLabelText(`Back to ${label}`);
            expect(back).toHaveAttribute('href', href);
            expect(screen.queryByLabelText('Home')).not.toBeInTheDocument();
        },
    );

    it.each(['Home', 'History', 'Trends', 'Plan'])(
        'keeps the brand mark and shows no back button on %s',
        (component) => {
            setMockPage({}, '/x', component);
            render(<MobileTopBar />);

            expect(screen.getByLabelText('Home')).toBeInTheDocument();
            expect(screen.queryByLabelText(/^Back to/)).not.toBeInTheDocument();
        },
    );

    it('shows the way back to Plan while Race is still loading', () => {
        setMockPage({}, '/', 'Home');
        render(<MobileTopBar />);

        act(() =>
            showPending({
                tab: 'plan',
                from: 'Home',
                href: '/race',
                scrollY: 0,
                visit: {} as PendingVisit,
            }),
        );
        expect(screen.getByLabelText('Back to Plan')).toBeInTheDocument();

        act(() => showPending(null));
        expect(screen.getByLabelText('Home')).toBeInTheDocument();
    });

    it('carries the gear to Settings on Profile, as the prototype does', () => {
        setMockPage({ auth: { user: makeUser() } }, '/profile', 'Profile');
        render(<MobileTopBar />);
        expect(screen.getByLabelText('Settings')).toHaveAttribute(
            'href',
            '/settings',
        );
        expect(screen.getByLabelText('Inbox')).toBeInTheDocument();
    });

    it('keeps the bell but drops the gear on Settings', () => {
        setMockPage(
            { auth: { user: makeUser() } },
            '/settings',
            'Settings/Index',
        );
        render(<MobileTopBar />);
        expect(screen.getByLabelText('Inbox')).toBeInTheDocument();
        expect(screen.queryByLabelText('Settings')).not.toBeInTheDocument();
    });

    it.each(['Runs/Show', 'Inbox'])(
        'leaves %s with the back chevron alone, no trailing controls',
        (component) => {
            setMockPage({ auth: { user: makeUser() } }, '/x', component);
            render(<MobileTopBar />);
            expect(screen.queryByLabelText('Inbox')).not.toBeInTheDocument();
            expect(screen.queryByLabelText('Settings')).not.toBeInTheDocument();
            expect(
                screen.queryByLabelText(/'s profile/),
            ).not.toBeInTheDocument();
        },
    );

    it('drops the Strava sync badge on a pushed screen', () => {
        setMockPage({ auth: { user: null }, stravaSync: null }, '/x', 'Inbox');
        render(<MobileTopBar />);
        expect(
            screen.queryByLabelText('Strava not connected'),
        ).not.toBeInTheDocument();
    });

    it('points back at a real url rather than relying on history', () => {
        setMockPage({}, '/activities/123', 'Runs/Show');
        render(<MobileTopBar />);
        const back = screen.getByLabelText('Back to History');
        expect(back.getAttribute('href')).toBe('/history');
        expect(back).toHaveClass('size-11', 'pressable');
    });

    it('returns to the recorded tab route from a run', () => {
        writeContextualOrigin({
            href: '/plan?day=2026-06-16',
            scrollY: 312,
            tab: 'plan',
        });
        setMockPage({}, '/activities/123', 'Runs/Show');
        render(<MobileTopBar />);

        expect(screen.getByLabelText('Back to Plan')).toHaveAttribute(
            'href',
            '/plan?day=2026-06-16',
        );
    });

    it('updates its Back link when an in-app origin arrives after the page swap', () => {
        setMockPage({}, '/activities/123', 'Runs/Show');
        render(<MobileTopBar />);

        expect(screen.getByLabelText('Back to History')).toHaveAttribute(
            'href',
            '/history',
        );

        act(() =>
            writeContextualOrigin({
                href: '/plan?day=2026-06-16',
                scrollY: 312,
                tab: 'plan',
            }),
        );

        expect(screen.getByLabelText('Back to Plan')).toHaveAttribute(
            'href',
            '/plan?day=2026-06-16',
        );
    });

    it('derives its Back link from the subscribed snapshot, not a storage read in render', () => {
        writeContextualOrigin({
            href: '/plan?day=2026-06-16',
            scrollY: 312,
            tab: 'plan',
        });
        setMockPage({}, '/activities/123', 'Runs/Show');
        render(<MobileTopBar />);

        expect(screen.getByLabelText('Back to Plan')).toHaveAttribute(
            'href',
            '/plan?day=2026-06-16',
        );
    });

    it('shows the avatar link to Profile when a user is signed in', () => {
        setMockPage({ auth: { user: makeUser({ name: 'Ada Lovelace' }) } });
        render(<MobileTopBar />);
        expect(screen.getByLabelText("Ada Lovelace's profile")).toHaveAttribute(
            'href',
            '/profile',
        );
    });

    it('omits the avatar link when there is no signed-in user', () => {
        setMockPage({ auth: { user: null } });
        render(<MobileTopBar />);
        expect(screen.queryByLabelText(/'s profile/)).not.toBeInTheDocument();
    });

    it('carries no Strava sync readout, which the prototype does not draw', () => {
        setMockPage({ auth: { user: null }, stravaSync: null });
        render(<MobileTopBar />);
        expect(screen.queryByLabelText(/^Strava/)).not.toBeInTheDocument();
    });

    it('pads the top by the safe-area inset so content clears the notch', () => {
        const { container } = render(<MobileTopBar />);
        expect(container.querySelector('header')).toHaveClass(
            'pt-[max(1rem,env(safe-area-inset-top))]',
        );
    });

    it('sits in normal flow and reserves its own space', () => {
        const { container } = render(<MobileTopBar />);
        const header = container.querySelector('header')!;
        expect(header.className).not.toMatch(/\bfixed\b|\bsticky\b/);
    });

    it.each(['Home', 'Runs/Show', 'Profile', 'Settings/Index'])(
        'draws no pill or glass behind any control on %s',
        (component) => {
            setMockPage({ auth: { user: makeUser() } }, '/x', component);
            render(<MobileTopBar />);

            const bar = screen.getByTestId('mobile-top-bar');
            [bar, ...within(bar).getAllByRole('link')].forEach((element) => {
                expect(element.className).not.toMatch(
                    /(^|\s)(bg|backdrop|shadow|ring)-/,
                );
            });
        },
    );

    it.each(['Home', 'Runs/Show', 'Profile', 'Settings/Index'])(
        'gives every control on %s a 44px tap area and the bar focus ring',
        (component) => {
            setMockPage({ auth: { user: makeUser() } }, '/x', component);
            render(<MobileTopBar />);

            screen.getAllByRole('link').forEach((link) => {
                expect(link.className).toMatch(/\b(size|h|min-h)-11\b/);
                expect(link).toHaveClass('focus-ring-top-bar');
            });
        },
    );
});

describe('MobileTopBar column cap', () => {
    it('caps the column only from 900px up', () => {
        const { container } = render(<MobileTopBar />);
        const box = container.querySelector('[class*="max-w-column"]')!;
        expect(box.classList.contains('max-w-column')).toBe(false);
        expect(box.classList.contains('min-[900px]:max-w-column')).toBe(true);
    });
});

describe('MobileTopBar while a phone pushes or pops', () => {
    let untrack: () => void = () => undefined;
    let stop: () => void = () => undefined;

    beforeEach(() => {
        vi.mocked(router.on).mockClear();
        vi.stubGlobal(
            'matchMedia',
            vi.fn((query: string) => ({ matches: query.includes('coarse') })),
        );
    });

    afterEach(() => {
        stop();
        untrack();
    });

    function startFrom(component: string, href: string) {
        setMockPage({ auth: { user: makeUser() } }, '/x', component);
        untrack = trackTabVisits(() => component);
        stop = startPushStack(() => component);
        render(<MobileTopBar />);
        const start = [...vi.mocked(router).on.mock.calls]
            .reverse()
            .find(([event]) => event === 'start')?.[1] as (
            event: GlobalEvent<'start'>,
        ) => void;
        act(() =>
            start({
                detail: {
                    visit: {
                        url: new URL(href, 'http://localhost'),
                        method: 'get',
                        async: false,
                        prefetch: false,
                    } as PendingVisit,
                },
            } as GlobalEvent<'start'>),
        );
    }

    it("wears the pushed screen's back chevron and gear the moment Profile is pushed", () => {
        startFrom('Home', '/profile');

        expect(screen.getByLabelText('Back to Today')).toHaveAttribute(
            'href',
            '/',
        );
        expect(screen.getByLabelText('Settings')).toBeInTheDocument();
        expect(screen.queryByLabelText('Home')).toBeNull();
    });

    it('wears the brand mark again the moment a run pops back to its tab', () => {
        startFrom('Runs/Show', '/history');

        expect(screen.getByLabelText('Home')).toBeInTheDocument();
        expect(screen.queryByLabelText(/^Back to/)).toBeNull();
    });
});
