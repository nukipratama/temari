import { router } from '@inertiajs/react';
import { act, renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { makeUser, setMockPage } from '@/test/setup';

import { useRaceOutcome } from './useRaceOutcome';

beforeEach(() => {
    vi.mocked(router.post).mockClear();
});

describe('useRaceOutcome', () => {
    it('posts each answer to the race it is about', () => {
        const { result } = renderHook(() => useRaceOutcome(7));

        act(() => result.current.confirmRun(99));
        act(() => result.current.saveTime(3_090));
        act(() => result.current.didNotRun());

        expect(
            vi.mocked(router.post).mock.calls.map((call) => call.slice(0, 2)),
        ).toEqual([
            ['/race/7/outcome', { outcome: 'confirmed', activity_id: 99 }],
            [
                '/race/7/outcome',
                { outcome: 'confirmed', finish_time_sec: 3_090 },
            ],
            ['/race/7/outcome', { outcome: 'did_not_run' }],
        ]);
    });

    it('is processing from the start of a save to its end', () => {
        const { result } = renderHook(() => useRaceOutcome(7));
        act(() => result.current.didNotRun());
        const visit = vi.mocked(router.post).mock.calls.at(-1);

        act(() => visit?.[2]?.onStart?.({} as never));
        expect(result.current.processing).toBe(true);

        act(() => visit?.[2]?.onFinish?.({} as never));
        expect(result.current.processing).toBe(false);
    });

    it('sends nothing for a demo visitor, and says why until it is closed', () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) } });
        const { result } = renderHook(() => useRaceOutcome(7));

        act(() => result.current.didNotRun());
        expect(router.post).not.toHaveBeenCalled();
        expect(result.current.demoBlocked).toBe(true);

        act(() => result.current.closeDemoBlocked());
        expect(result.current.demoBlocked).toBe(false);
    });
});
