import { router } from '@inertiajs/react';
import { act, cleanup, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { back, settle } from '@/test/overlayHistory';

import { useLeaveGuard } from './useLeaveGuard';

type Visit = { method: string; url: URL };

let onBefore: ((event: { detail: { visit: Visit } }) => unknown) | undefined;
const pagePopstate = vi.fn();

function tryVisit(path: string, method = 'get') {
    let result: unknown;
    act(() => {
        result = onBefore?.({
            detail: {
                visit: { method, url: new URL(path, window.location.href) },
            },
        });
    });

    return result;
}

function closePage() {
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);

    return event;
}

beforeEach(() => {
    onBefore = undefined;
    vi.mocked(router.visit).mockReset();
    vi.mocked(router.on).mockImplementation(((
        name: string,
        handler: typeof onBefore,
    ) => {
        if (name === 'before') {
            onBefore = handler;
        }

        return () => {
            if (name === 'before') {
                onBefore = undefined;
            }
        };
    }) as never);
    window.history.pushState({ page: 'settings' }, '');
    window.addEventListener('popstate', pagePopstate);
});

afterEach(async () => {
    cleanup();
    await settle();
    window.removeEventListener('popstate', pagePopstate);
    pagePopstate.mockClear();
});

describe('useLeaveGuard', () => {
    it('stays out of the way while there is nothing to lose', async () => {
        const { result } = renderHook(() => useLeaveGuard(false));
        const action = vi.fn();

        expect(onBefore).toBeUndefined();
        expect(closePage().defaultPrevented).toBe(false);
        act(() => result.current.confirmLeave(action));
        expect(action).toHaveBeenCalledOnce();

        await back();
        expect(pagePopstate).toHaveBeenCalledOnce();
        expect(result.current.asking).toBe(false);
    });

    it('holds a link to another page until the runner leaves', async () => {
        const { result } = renderHook(() => useLeaveGuard(true));

        expect(tryVisit('/profile')).toBe(false);
        expect(result.current.asking).toBe(true);

        act(() => result.current.leave());
        await settle();

        expect(router.visit).toHaveBeenCalledExactlyOnceWith(
            new URL('/profile', window.location.href).href,
            expect.anything(),
        );
        expect(result.current.asking).toBe(false);
        expect(pagePopstate).not.toHaveBeenCalled();
    });

    it('lets saves and same-page visits through', () => {
        const { result } = renderHook(() => useLeaveGuard(true));

        expect(tryVisit('/settings/zones', 'patch')).toBeUndefined();
        expect(tryVisit(window.location.pathname)).toBeUndefined();
        expect(result.current.asking).toBe(false);
    });

    it('forgets the link when the runner stays, and asks again next time', () => {
        const { result } = renderHook(() => useLeaveGuard(true));

        tryVisit('/profile');
        act(() => result.current.stay());

        expect(result.current.asking).toBe(false);
        expect(router.visit).not.toHaveBeenCalled();
        expect(tryVisit('/profile')).toBe(false);
        expect(result.current.asking).toBe(true);
    });

    it('asks on Back every time, and leaves only when told to', async () => {
        const { result } = renderHook(() => useLeaveGuard(true));

        await back();
        expect(result.current.asking).toBe(true);
        expect(pagePopstate).not.toHaveBeenCalled();

        act(() => result.current.stay());
        await back();
        expect(result.current.asking).toBe(true);
        expect(pagePopstate).not.toHaveBeenCalled();

        act(() => result.current.leave());
        await settle();
        expect(pagePopstate).toHaveBeenCalledOnce();
    });

    it('holds an action such as logging out', async () => {
        const { result } = renderHook(() => useLeaveGuard(true));
        const action = vi.fn();

        act(() => result.current.confirmLeave(action));
        expect(action).not.toHaveBeenCalled();
        expect(result.current.asking).toBe(true);

        act(() => result.current.leave());
        await settle();
        expect(action).toHaveBeenCalledOnce();
    });

    it('guards the page again when the visit it let go never arrived', async () => {
        const { result } = renderHook(() => useLeaveGuard(true));
        tryVisit('/profile');
        act(() => result.current.leave());
        await settle();
        expect(closePage().defaultPrevented).toBe(false);

        const options = vi.mocked(router).visit.mock.calls[0]?.[1];
        act(() => void options?.onNetworkError?.(new Error('offline')));

        expect(closePage().defaultPrevented).toBe(true);
    });

    it('has the browser warn on close only while there is something to lose', () => {
        const { rerender } = renderHook(
            ({ active }: { active: boolean }) => useLeaveGuard(active),
            { initialProps: { active: true } },
        );
        expect(closePage().defaultPrevented).toBe(true);

        rerender({ active: false });
        expect(closePage().defaultPrevented).toBe(false);
    });

    it('gives Back to the page again once the changes are gone', async () => {
        const { rerender } = renderHook(
            ({ active }: { active: boolean }) => useLeaveGuard(active),
            { initialProps: { active: true } },
        );

        rerender({ active: false });
        await settle();
        await back();

        expect(pagePopstate).toHaveBeenCalledOnce();
    });
});
