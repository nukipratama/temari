import { router } from '@inertiajs/react';
import { act, cleanup, renderHook } from '@testing-library/react';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vitest';

import { back, settle } from '@/test/overlayHistory';

import {
    goBackPastOverlays,
    popOverlays,
    useOverlayHistory,
} from './useOverlayHistory';

type StartHandler = (event: {
    detail: { visit: { preserveState: unknown; prefetch: boolean } };
}) => void;

const inertiaPopstate = vi.fn();
let onVisitStart: StartHandler;
let onBeforeUpdate: (event: { detail: { page: { url: string } } }) => void;
let onVisitSuccess: () => void;

function inertiaHandler(name: string) {
    return vi
        .mocked(router)
        .on.mock.calls.find(([event]) => event === name)?.[1];
}

beforeAll(() => {
    // test/setup.ts installed the manager; this stands in for Inertia's own listener, registered after it.
    onVisitStart = inertiaHandler('start') as StartHandler;
    onBeforeUpdate = inertiaHandler('beforeUpdate') as typeof onBeforeUpdate;
    onVisitSuccess = inertiaHandler('success') as typeof onVisitSuccess;
    window.addEventListener('popstate', inertiaPopstate);
});

beforeEach(() => {
    // A page entry to go Back from, above whatever the last test left behind.
    window.history.pushState({ page: 'current' }, '');
});

afterEach(async () => {
    cleanup();
    await settle();
    inertiaPopstate.mockClear();
});

function overlay(initiallyOpen = true, stays = false) {
    const onClose = vi.fn();
    const hook = renderHook(
        ({ open }: { open: boolean }) =>
            useOverlayHistory(open, onClose, stays),
        { initialProps: { open: initiallyOpen } },
    );

    return {
        onClose,
        close: () => hook.rerender({ open: false }),
        unmount: hook.unmount,
    };
}

describe('useOverlayHistory', () => {
    it('pushes nothing while closed', () => {
        const before = window.history.length;
        overlay(false);

        expect(window.history.length).toBe(before);
    });

    it('closes the overlay on Back without the page seeing it', async () => {
        const first = overlay();

        await back();

        expect(first.onClose).toHaveBeenCalledOnce();
        expect(inertiaPopstate).not.toHaveBeenCalled();
        first.close();
    });

    it('pops its own entry when closed another way, so the next Back is the page’s', async () => {
        const sheet = overlay();

        sheet.close();
        await settle();

        expect(inertiaPopstate).not.toHaveBeenCalled();

        await back();

        expect(inertiaPopstate).toHaveBeenCalledOnce();
        expect(sheet.onClose).not.toHaveBeenCalled();
    });

    it('pops its entry on unmount while open', async () => {
        const sheet = overlay();

        sheet.unmount();
        await settle();
        await back();

        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('closes stacked overlays one per Back, topmost first', async () => {
        const lower = overlay();
        const upper = overlay();

        await back();
        expect(upper.onClose).toHaveBeenCalledOnce();
        expect(lower.onClose).not.toHaveBeenCalled();
        upper.close();

        await back();
        expect(lower.onClose).toHaveBeenCalledOnce();
        lower.close();

        expect(inertiaPopstate).not.toHaveBeenCalled();
        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('drops a lower overlay’s entry along with the upper one once both are closed', async () => {
        const lower = overlay();
        const upper = overlay();

        lower.close();
        await settle();
        await back();

        expect(upper.onClose).toHaveBeenCalledOnce();
        upper.close();
        await settle();
        expect(inertiaPopstate).not.toHaveBeenCalled();

        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('keeps the page state a same-URL visit wrote into the overlay’s entry', async () => {
        window.history.replaceState({ page: 'before' }, '');
        const sheet = overlay();
        window.history.replaceState({ page: 'after' }, '');

        sheet.close();
        await settle();

        expect(window.history.state).toEqual({ page: 'after' });
    });

    it('keeps the page state a background reload wrote while the overlay closes on Back', async () => {
        const sheet = overlay();
        window.history.replaceState({ page: 'reloaded' }, '');
        onVisitSuccess();

        await back();

        expect(sheet.onClose).toHaveBeenCalledOnce();
        expect(window.history.state).toEqual({ page: 'reloaded' });
        sheet.close();
    });

    it('leaves the pushed page in place when a state-preserving visit lands on another URL', async () => {
        const sheet = overlay();

        act(() => onBeforeUpdate({ detail: { page: { url: '/login' } } }));
        window.history.pushState({ page: 'login' }, '', '/login');
        sheet.unmount();
        await settle();

        expect(sheet.onClose).toHaveBeenCalledOnce();
        expect(window.location.pathname).toBe('/login');
        expect(window.history.state).toEqual({ page: 'login' });
        expect(inertiaPopstate).not.toHaveBeenCalled();
    });

    it('keeps overlays open through a same-URL page update', async () => {
        const sheet = overlay();

        act(() =>
            onBeforeUpdate({
                detail: { page: { url: window.location.pathname } },
            }),
        );
        await back();

        expect(sheet.onClose).toHaveBeenCalledOnce();
        expect(inertiaPopstate).not.toHaveBeenCalled();
        sheet.close();
    });

    it('closes every overlay and pops their entries when a visit replaces the page', async () => {
        const lower = overlay();
        const upper = overlay();

        act(() =>
            onVisitStart({
                detail: { visit: { preserveState: false, prefetch: false } },
            }),
        );
        await settle();

        expect(upper.onClose).toHaveBeenCalledOnce();
        expect(lower.onClose).toHaveBeenCalledOnce();
        expect(inertiaPopstate).not.toHaveBeenCalled();
        upper.close();
        lower.close();

        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('leaves overlays open through a visit that preserves state', async () => {
        const sheet = overlay();

        act(() =>
            onVisitStart({
                detail: { visit: { preserveState: true, prefetch: false } },
            }),
        );
        act(() =>
            onVisitStart({
                detail: { visit: { preserveState: false, prefetch: true } },
            }),
        );
        await settle();

        expect(sheet.onClose).not.toHaveBeenCalled();
        await back();
        expect(sheet.onClose).toHaveBeenCalledOnce();
        sheet.close();
    });

    it('ignores visits with no overlay open', async () => {
        act(() =>
            onVisitStart({
                detail: { visit: { preserveState: false, prefetch: false } },
            }),
        );
        onBeforeUpdate({ detail: { page: { url: '/elsewhere' } } });
        onVisitSuccess();
        await settle();

        expect(inertiaPopstate).not.toHaveBeenCalled();
    });

    it('keeps an entry that stays in place through every Back', async () => {
        const page = overlay(true, true);

        await back();
        await back();
        expect(page.onClose).toHaveBeenCalledTimes(2);
        expect(inertiaPopstate).not.toHaveBeenCalled();

        page.close();
        await settle();
        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('does not take a link within the page for Back', async () => {
        const page = overlay(true, true);
        const follow = () => {
            window.history.pushState(null, '', '#main-content');
            window.dispatchEvent(new PopStateEvent('popstate'));
        };

        follow();
        expect(page.onClose).not.toHaveBeenCalled();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
        inertiaPopstate.mockClear();

        await back();
        expect(page.onClose).not.toHaveBeenCalled();
        expect(window.location.hash).toBe('');

        await back();
        expect(page.onClose).toHaveBeenCalledOnce();

        follow();
        inertiaPopstate.mockClear();
        page.close();
        await settle();
        expect(window.location.hash).toBe('');
        expect(inertiaPopstate).not.toHaveBeenCalled();

        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('closes a dialog above a staying entry before telling that entry', async () => {
        const page = overlay(true, true);
        const dialog = overlay();

        await back();
        expect(dialog.onClose).toHaveBeenCalledOnce();
        expect(page.onClose).not.toHaveBeenCalled();
        dialog.close();

        await back();
        expect(page.onClose).toHaveBeenCalledOnce();
        page.close();
    });

    it('takes every entry off at once, leaving the page where it was', async () => {
        const lower = overlay(true, true);
        const upper = overlay();

        act(() => popOverlays());
        await settle();
        expect(upper.onClose).toHaveBeenCalledOnce();
        expect(lower.onClose).not.toHaveBeenCalled();
        expect(inertiaPopstate).not.toHaveBeenCalled();

        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('has nothing to pop with no overlay open', async () => {
        popOverlays();
        await settle();
        await back();

        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('goes back to the page before, past everything on top of this one', async () => {
        window.history.replaceState({ page: 'before' }, '');
        window.history.pushState({ page: 'current' }, '');
        overlay(true, true);
        overlay();

        act(() => expect(goBackPastOverlays()).toBe(true));
        await settle();

        expect(inertiaPopstate).toHaveBeenCalledOnce();
        expect(window.history.state).toEqual({ page: 'before' });
    });

    it('stays on the page, without its overlays, when nothing is behind it', async () => {
        const page = overlay(true, true);
        const length = vi
            .spyOn(History.prototype, 'length', 'get')
            .mockReturnValue(2);

        act(() => expect(goBackPastOverlays()).toBe(false));
        length.mockRestore();
        await settle();

        expect(inertiaPopstate).not.toHaveBeenCalled();
        expect(window.history.state).toEqual({ page: 'current' });
        page.close();
    });

    it('gives an overlay opened while the last one is still being popped an entry of its own', async () => {
        const first = overlay();
        first.close();
        const second = overlay();
        await settle();

        await back();
        expect(second.onClose).toHaveBeenCalledOnce();
        expect(inertiaPopstate).not.toHaveBeenCalled();

        second.close();
        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('adds no entry for an overlay closed before its turn came', async () => {
        const first = overlay();
        first.close();
        overlay().close();
        await settle();

        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('closes an overlay still waiting for its entry when a visit replaces the page', async () => {
        const first = overlay();
        first.close();
        const second = overlay();

        act(() =>
            onVisitStart({
                detail: { visit: { preserveState: false, prefetch: false } },
            }),
        );
        await settle();
        expect(second.onClose).toHaveBeenCalledOnce();

        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('returns to the page when a Back overtook the entry and left it', async () => {
        const here = window.location.pathname;
        window.history.replaceState({ page: 'before' }, '', '/before');
        window.history.pushState({ page: 'current' }, '', here);
        const page = overlay(true, true);
        const dialog = overlay();

        window.history.go(-3);
        await settle();

        expect(window.location.pathname).toBe(here);
        expect(window.history.state).toEqual({ page: 'current' });
        expect(dialog.onClose).toHaveBeenCalledOnce();
        expect(inertiaPopstate).not.toHaveBeenCalled();
        dialog.close();

        await back();
        expect(page.onClose).toHaveBeenCalledOnce();
        expect(window.location.pathname).toBe(here);

        act(() => void goBackPastOverlays());
        await settle();
        expect(window.location.pathname).toBe('/before');
        window.history.replaceState(null, '', here);
    });

    it.each([
        ['an overlay waits for its entry', 1],
        ['another pop is owed', 2],
    ])(
        'returns to the page when a Back merges into a pop while %s',
        async (_, overlays) => {
            const here = window.location.pathname;
            window.history.replaceState({ page: 'before' }, '', '/before');
            window.history.pushState({ page: 'current' }, '', here);
            const open = Array.from({ length: overlays }, () => overlay());
            const go = window.history.go.bind(window.history);
            const merged = vi
                .spyOn(window.history, 'go')
                .mockImplementationOnce(() => go(-overlays - 1));

            open.reverse().forEach((sheet) => sheet.close());
            const page = overlay(true, true);
            await settle();
            merged.mockRestore();
            expect(window.location.pathname).toBe(here);
            expect(window.history.state).toEqual({ page: 'current' });
            expect(inertiaPopstate).not.toHaveBeenCalled();

            await back();
            expect(page.onClose).toHaveBeenCalledOnce();
            expect(window.location.pathname).toBe(here);

            act(() => void goBackPastOverlays());
            await settle();
            expect(window.location.pathname).toBe('/before');
            window.history.replaceState(null, '', here);
        },
    );

    it('pops one overlay after another when they close moments apart', async () => {
        const lower = overlay();
        const upper = overlay();

        upper.close();
        lower.close();
        await settle();

        await back();
        expect(inertiaPopstate).toHaveBeenCalledOnce();
    });

    it('asks the browser for one pop at a time', async () => {
        const go = vi.spyOn(window.history, 'go');
        const lower = overlay();
        const upper = overlay();

        upper.close();
        lower.close();
        expect(go).toHaveBeenCalledOnce();

        await settle();
        expect(go).toHaveBeenCalledTimes(2);
        go.mockRestore();
    });
});
