import { router } from '@inertiajs/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { writeContextualOrigin } from '@/lib/navigationMemory';

import {
    isPushedScreen,
    navDirection,
    prefersReducedMotion,
    screenForPath,
    slideHistoryTraversals,
    slidesScreens,
    startSlide,
    visitDirection,
} from './pushSlide';

function setMedia({ coarse = true, reduced = false } = {}): void {
    vi.stubGlobal(
        'matchMedia',
        vi.fn((query: string) => ({
            matches: query.includes('coarse') ? coarse : reduced,
        })),
    );
}

interface FakeTransition {
    update: () => unknown;
    skipTransition: ReturnType<typeof vi.fn>;
    end: () => Promise<void>;
}

function fakeViewTransitions(): FakeTransition[] {
    const started: FakeTransition[] = [];
    document.startViewTransition = vi.fn((update: () => unknown) => {
        let end = () => undefined as void;
        const finished = new Promise<void>((resolve) => {
            end = resolve;
        });
        const entry: FakeTransition = {
            update,
            skipTransition: vi.fn(),
            end: async () => {
                end();
                await finished;
                await Promise.resolve();
            },
        };
        started.push(entry);

        return {
            ready: Promise.resolve(),
            finished,
            updateCallbackDone: Promise.resolve(),
            skipTransition: entry.skipTransition,
        } as unknown as ViewTransition;
    });

    return started;
}

function handlerFor(name: 'navigate' | 'start') {
    const call = [...vi.mocked(router).on.mock.calls]
        .reverse()
        .find(([event]) => event === name);
    if (!call) {
        throw new Error(`router.on was never called for "${name}"`);
    }
    return call[1] as (event?: {
        detail: { visit: { async: boolean } };
    }) => void;
}

describe('pushSlide', () => {
    afterEach(() => {
        Reflect.deleteProperty(document, 'startViewTransition');
        delete document.documentElement.dataset.navSlide;
    });

    it('slides screens only under a coarse pointer', () => {
        setMedia({ coarse: true });
        expect(slidesScreens()).toBe(true);

        setMedia({ coarse: false });
        expect(slidesScreens()).toBe(false);
    });

    it('reads reduced motion at call time', () => {
        setMedia({ reduced: true });
        expect(prefersReducedMotion()).toBe(true);

        setMedia({ reduced: false });
        expect(prefersReducedMotion()).toBe(false);
    });

    it('treats a browser without matchMedia as a desktop with motion', () => {
        vi.stubGlobal('matchMedia', undefined);

        expect(slidesScreens()).toBe(false);
        expect(prefersReducedMotion()).toBe(false);
    });

    it('marks the direction on the root for the length of the transition', async () => {
        const started = fakeViewTransitions();
        const update = vi.fn();

        startSlide('push', update);

        expect(document.documentElement.dataset.navSlide).toBe('push');
        started[0]?.update();
        expect(update).toHaveBeenCalledOnce();

        await started[0]?.end();

        expect(document.documentElement.dataset.navSlide).toBeUndefined();
    });

    it('leaves the mark to a newer slide that started before the older one ended', async () => {
        const started = fakeViewTransitions();

        startSlide('push', vi.fn());
        startSlide('pop', vi.fn());
        await started[0]?.end();

        expect(document.documentElement.dataset.navSlide).toBe('pop');
    });

    it('updates at once where the browser has no view transitions', () => {
        const update = vi.fn();

        expect(startSlide('push', update)).toBeNull();
        expect(update).toHaveBeenCalledOnce();
        expect(document.documentElement.dataset.navSlide).toBeUndefined();
    });

    it('updates at once on a hidden tab', () => {
        fakeViewTransitions();
        const hidden = vi
            .spyOn(document, 'visibilityState', 'get')
            .mockReturnValue('hidden');
        const update = vi.fn();

        expect(startSlide('pop', update)).toBeNull();
        expect(update).toHaveBeenCalledOnce();
        hidden.mockRestore();
    });
});

describe('visitDirection', () => {
    beforeEach(() => {
        setMedia();
        window.history.replaceState(null, '', '/plan');
        window.sessionStorage.clear();
    });

    it('slides the bell from a tab into Inbox', () => {
        expect(visitDirection('Plan', new URL('http://localhost/inbox'))).toBe(
            'push',
        );
    });

    it('pops a run back to the tab it remembers as its origin', () => {
        window.history.replaceState(null, '', '/activities/12');
        writeContextualOrigin({ href: '/plan', scrollY: 0, tab: 'plan' });

        expect(
            visitDirection('Runs/Show', new URL('http://localhost/plan')),
        ).toBe('pop');
    });

    it('leaves a reload of the screen on show alone', () => {
        window.history.replaceState(null, '', '/inbox');

        expect(
            visitDirection('Inbox', new URL('http://localhost/inbox?page=2')),
        ).toBeNull();
    });

    it('leaves every visit alone under a fine pointer', () => {
        setMedia({ coarse: false });

        expect(
            visitDirection('Plan', new URL('http://localhost/inbox')),
        ).toBeNull();
    });
});

const ENCRYPTED = { page: 'encrypted' };

function trackerNavigate(): () => void {
    const call = vi
        .mocked(router.on)
        .mock.calls.find(([event]) => event === 'navigate');
    if (!call) {
        throw new Error('router.on was never called for "navigate"');
    }
    return call[1] as () => void;
}

function setHistoryIndex(index: number | null): void {
    vi.stubGlobal(
        'navigation',
        index === null ? undefined : { currentEntry: { index } },
    );
}

describe('slideHistoryTraversals', () => {
    let component = 'Runs/Show';
    let untrack: () => void;
    let inertia = vi.fn<(event: PopStateEvent) => void>();

    function showPage(
        path: string,
        shown: string,
        index: number | null = null,
    ) {
        window.history.replaceState(null, '', path);
        setHistoryIndex(index);
        component = shown;
        trackerNavigate()();
    }

    beforeEach(() => {
        setMedia();
        window.sessionStorage.clear();
        vi.mocked(router.on).mockClear();
        inertia = vi.fn();
        untrack = slideHistoryTraversals(() => component);
        showPage('/activities/12', 'Runs/Show');
        window.addEventListener('popstate', inertia);
    });

    afterEach(() => {
        window.removeEventListener('popstate', inertia);
        untrack();
        Reflect.deleteProperty(document, 'startViewTransition');
        delete document.documentElement.dataset.navSlide;
    });

    function popTo(
        path: string,
        {
            state = ENCRYPTED,
            index = null,
            animatedByBrowser = false,
        }: {
            state?: unknown;
            index?: number | null;
            animatedByBrowser?: boolean;
        } = {},
    ) {
        window.history.replaceState(null, '', path);
        setHistoryIndex(index);
        const event = new PopStateEvent('popstate', { state });
        Object.defineProperty(event, 'hasUAVisualTransition', {
            value: animatedByBrowser,
        });
        window.dispatchEvent(event);
    }

    it('holds Back to the back target until the slide has captured the old screen, then replays it', async () => {
        const started = fakeViewTransitions();

        popTo('/history');

        expect(inertia).not.toHaveBeenCalled();
        expect(document.documentElement.dataset.navSlide).toBe('pop');

        const swapped = started[0]?.update() as Promise<void>;

        expect(inertia).toHaveBeenCalledOnce();
        expect(inertia.mock.calls[0]?.[0].state).toBe(ENCRYPTED);

        handlerFor('navigate')();
        await expect(swapped).resolves.toBeUndefined();
    });

    it('lets go of the transition if Inertia reloads the page instead', async () => {
        const started = fakeViewTransitions();

        popTo('/history');
        const swapped = started[0]?.update() as Promise<void>;
        handlerFor('start')({ detail: { visit: { async: false } } });

        await expect(swapped).resolves.toBeUndefined();
    });

    it('keeps holding the transition through a background reload that starts before the page is restored', async () => {
        const started = fakeViewTransitions();
        let settled = false;

        popTo('/history');
        const swapped = started[0]?.update() as Promise<void>;
        void swapped.then(() => {
            settled = true;
        });
        handlerFor('start')({ detail: { visit: { async: true } } });
        await Promise.resolve();

        expect(settled).toBe(false);

        handlerFor('navigate')();
        await expect(swapped).resolves.toBeUndefined();
    });

    it('pops Back from a pushed screen to wherever it was opened from', () => {
        fakeViewTransitions();
        showPage('/inbox', 'Inbox', 4);

        popTo('/plan', { index: 3 });

        expect(document.documentElement.dataset.navSlide).toBe('pop');
    });

    it('pushes Forward into a pushed screen', () => {
        fakeViewTransitions();
        showPage('/plan', 'Plan', 3);

        popTo('/inbox', { index: 4 });

        expect(document.documentElement.dataset.navSlide).toBe('push');
    });

    it.each([
        ['Back between tabs', '/plan', 'Plan', 4, '/', 3],
        ['Forward onto a tab', '/inbox', 'Inbox', 3, '/plan', 4],
    ])('keeps the fade for %s', (_, from, shown, at, to, index) => {
        fakeViewTransitions();
        showPage(from, shown, at);

        popTo(to, { index });

        expect(inertia).toHaveBeenCalledOnce();
        expect(document.startViewTransition).not.toHaveBeenCalled();
    });

    it('slides only a return to the back target without the Navigation API', () => {
        fakeViewTransitions();
        showPage('/inbox', 'Inbox');

        popTo('/plan');

        expect(document.startViewTransition).not.toHaveBeenCalled();
    });

    it.each([
        [
            'an overlay closing on the same page',
            '/activities/12',
            ENCRYPTED,
            false,
        ],
        ['a state with no Inertia page', '/history', null, false],
        ['a gesture the browser already animated', '/history', ENCRYPTED, true],
    ])('passes %s straight to Inertia', (_, path, state, animatedByBrowser) => {
        fakeViewTransitions();

        popTo(path, { state, animatedByBrowser });

        expect(inertia).toHaveBeenCalledOnce();
        expect(document.startViewTransition).not.toHaveBeenCalled();
    });

    it.each([
        ['a fine pointer', { coarse: false }],
        ['reduced motion', { reduced: true }],
    ])('passes Back straight to Inertia under %s', (_, media) => {
        fakeViewTransitions();
        setMedia(media);

        popTo('/history');

        expect(inertia).toHaveBeenCalledOnce();
        expect(document.startViewTransition).not.toHaveBeenCalled();
    });

    it('stops listening once untracked', () => {
        const offNavigate = vi.fn();
        vi.mocked(router.on).mockReturnValueOnce(offNavigate);
        fakeViewTransitions();
        untrack();
        slideHistoryTraversals(() => component)();

        popTo('/history');

        expect(offNavigate).toHaveBeenCalledOnce();
        expect(inertia).toHaveBeenCalledOnce();
    });
});

describe('pushSlide directions', () => {
    describe('screenForPath', () => {
        it.each([
            ['/', 'Home'],
            ['/plan', 'Plan'],
            ['/race', 'Race'],
            ['/trends', 'Trends'],
            ['/history', 'History'],
            ['/activities/42', 'Runs/Show'],
            ['/inbox', 'Inbox'],
            ['/profile', 'Profile'],
            ['/settings', 'Settings/Index'],
            ['/records', 'Records/Index'],
            ['/records/half_marathon', 'Records/Show'],
        ])('maps %s to %s', (path, component) => {
            expect(screenForPath(path)).toBe(component);
        });

        it.each([
            '/activities/42/effort',
            '/activities/x',
            '/records/5km/extra',
            '/login',
        ])('knows nothing of %s', (path) => {
            expect(screenForPath(path)).toBeNull();
        });
    });

    describe('navDirection', () => {
        it.each([
            ['History', 'Runs/Show'],
            ['Home', 'Inbox'],
            ['Plan', 'Inbox'],
            ['Trends', 'Profile'],
            ['History', 'Settings/Index'],
            ['Profile', 'Settings/Index'],
            ['Inbox', 'Runs/Show'],
            ['Runs/Show', 'Runs/Show'],
            ['Profile', 'Inbox'],
            ['Profile', 'Records/Index'],
            ['Trends', 'Records/Index'],
            ['Trends', 'Records/Show'],
            ['Records/Index', 'Records/Show'],
            ['Records/Show', 'Runs/Show'],
        ])('pushes from %s into %s', (from, to) => {
            expect(navDirection(from, to)).toBe('push');
        });

        it.each([
            ['Runs/Show', 'History'],
            ['Inbox', 'Home'],
            ['Profile', 'Home'],
            ['Settings/Index', 'Profile'],
            ['Records/Index', 'Trends'],
            ['Records/Show', 'Records/Index'],
            ['Race', 'Plan'],
        ])('pops from %s back to its back target %s', (from, to) => {
            expect(navDirection(from, to)).toBe('pop');
        });

        it('pops a run back to the tab it was opened from, not History', () => {
            const origin = {
                href: '/plan?day=2026-10-12',
                scrollY: 0,
                tab: 'plan' as const,
            };

            expect(navDirection('Runs/Show', 'Plan', origin)).toBe('pop');
            expect(navDirection('Runs/Show', 'History', origin)).toBeNull();
        });

        it('pops a run back to the record page it was opened from', () => {
            const origin = {
                href: '/records/5k',
                scrollY: 0,
                tab: null,
                screen: 'Records/Show' as const,
            };

            expect(navDirection('Runs/Show', 'Records/Show', origin)).toBe(
                'pop',
            );
            expect(navDirection('Runs/Show', 'History', origin)).toBeNull();
        });

        it.each([
            ['Home', 'Plan'],
            ['Inbox', 'Plan'],
            ['Runs/Show', 'Home'],
            ['Settings/Index', 'Home'],
        ])('keeps the fade from %s to %s', (from, to) => {
            expect(navDirection(from, to)).toBeNull();
        });

        it('has no direction to an unknown screen', () => {
            expect(navDirection('History', null)).toBeNull();
        });
    });

    it.each([
        ['Runs/Show', true],
        ['Inbox', true],
        ['Profile', true],
        ['Settings/Index', true],
        ['Home', false],
        ['Race', true],
        ['Plan', false],
    ])('counts %s as pushed: %s', (component, pushed) => {
        expect(isPushedScreen(component)).toBe(pushed);
    });
});
