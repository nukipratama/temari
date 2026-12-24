import { router } from '@inertiajs/react';
import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { type SettingsValues } from '@/lib/settingsDraft';
import { makeUser, setMockPage } from '@/test/setup';

import { SAVED_NOTICE_MS, useSettingsDraft } from './useSettingsDraft';

const SAVED: Omit<SettingsValues, 'theme'> = {
    notifications: {
        notifications_enabled: true,
        briefing_push_enabled: true,
        briefing_push_minute: null,
        telegram_enabled: true,
        push_enabled: true,
    },
    training: {
        experience_level: null,
        sessions_per_week: 4,
        run_days: [1, 3, 5, 6],
        long_run_day: 6,
    },
    zones: {
        max_hr: 180,
        resting_hr: 55,
        bounds: { Z1: 116, Z2: 138, Z3: 154, Z4: 168, Z5: 176 },
    },
};

const MUTED = { ...SAVED.notifications, telegram_enabled: false };
const EXPERIENCED = {
    ...SAVED.training,
    experience_level: 'experienced' as const,
};
const HIGHER_MAX = { ...SAVED.zones, max_hr: 190 };

function renderDraft() {
    return renderHook((saved: typeof SAVED) => useSettingsDraft(saved), {
        initialProps: SAVED,
    });
}

const sentUrls = () => vi.mocked(router).patch.mock.calls.map(([url]) => url);

/** Answers the latest request the way Inertia would. */
function answer(outcome: 'accepted' | 'refused', info: string | null = null) {
    const options = vi.mocked(router).patch.mock.lastCall?.[2];
    act(() => {
        if (outcome === 'accepted') {
            void options?.onSuccess?.({ props: { flash: { info } } } as never);
        }
        options?.onFinish?.({} as never);
    });
}

beforeEach(() => {
    vi.useFakeTimers();
    localStorage.clear();
    delete document.documentElement.dataset.theme;
    vi.mocked(router.patch).mockReset();
    setMockPage({ auth: { user: makeUser() }, flash: {} });
});

afterEach(() => {
    vi.useRealTimers();
});

describe('useSettingsDraft', () => {
    it('starts with the saved values and nothing to save', () => {
        const { result } = renderDraft();

        expect(result.current.values).toEqual({ ...SAVED, theme: 'system' });
        expect(result.current.count).toBe(0);
        act(() => result.current.save());
        expect(router.patch).not.toHaveBeenCalled();
    });

    it('counts changes across groups, sends none, and undoes them all', () => {
        const { result } = renderDraft();

        act(() => result.current.change('notifications', MUTED));
        expect(result.current.rebuildsPlan).toBe(false);
        act(() => result.current.change('training', EXPERIENCED));

        expect(result.current.count).toBe(2);
        expect(result.current.rebuildsPlan).toBe(true);
        expect(router.patch).not.toHaveBeenCalled();

        act(() => result.current.undo());
        expect(result.current.count).toBe(0);
        expect(result.current.values.notifications).toEqual(
            SAVED.notifications,
        );
    });

    it('stops counting a change that was put back by hand', () => {
        const { result } = renderDraft();

        act(() => result.current.change('notifications', MUTED));
        act(() =>
            result.current.change('notifications', { ...SAVED.notifications }),
        );

        expect(result.current.count).toBe(0);
    });

    it('sends nothing while something is wrong', () => {
        const { result } = renderDraft();
        act(() =>
            result.current.change('training', {
                ...SAVED.training,
                run_days: [1],
            }),
        );

        act(() => result.current.save());

        expect(result.current.problem).toBe(
            'pick 3 more days to match 4x a week',
        );
        expect(router.patch).not.toHaveBeenCalled();
    });

    it('sends nothing while the long run day is missing', () => {
        const { result } = renderDraft();
        act(() =>
            result.current.change('training', {
                ...SAVED.training,
                long_run_day: null,
            }),
        );

        act(() => result.current.save());

        expect(result.current.problem).toBe('pick the long run day');
        expect(router.patch).not.toHaveBeenCalled();
    });

    it('saves the theme on the device, only once save is tapped', () => {
        const { result } = renderDraft();

        act(() => result.current.change('theme', 'dark'));
        expect(document.documentElement.dataset.theme).toBeUndefined();

        act(() => result.current.save());
        expect(document.documentElement.dataset.theme).toBe('dark');
        expect(localStorage.getItem('temari-theme')).toBe('dark');
        expect(result.current.count).toBe(0);
        expect(result.current.state).toEqual({ phase: 'saved', plan: null });
        expect(router.patch).not.toHaveBeenCalled();
    });

    it('sends one group at a time, the plan ones last, then says so for a moment', () => {
        const { result, rerender } = renderDraft();
        act(() => result.current.change('training', EXPERIENCED));
        act(() => result.current.change('notifications', MUTED));

        act(() => result.current.save());
        expect(result.current.state).toEqual({ phase: 'saving', plan: true });
        expect(router.patch).toHaveBeenCalledExactlyOnceWith(
            '/profile/notifications',
            MUTED,
            expect.objectContaining({ preserveScroll: true }),
        );

        rerender({ ...SAVED, notifications: MUTED });
        answer('accepted');
        expect(sentUrls()).toEqual([
            '/profile/notifications',
            '/settings/training-preferences',
        ]);

        rerender({ ...SAVED, notifications: MUTED, training: EXPERIENCED });
        answer('accepted');
        expect(result.current.count).toBe(0);
        expect(result.current.state).toEqual({
            phase: 'saved',
            plan: 'rebuilt',
        });

        act(() => {
            vi.advanceTimersByTime(SAVED_NOTICE_MS);
        });
        expect(result.current.state).toEqual({ phase: 'editing' });
    });

    it.each([
        ['zones', HIGHER_MAX, null],
        ['training', EXPERIENCED, 'The plan update is queued.'],
    ] as const)(
        'says the plan is still being rebuilt after %s that queue it',
        (group, value, info) => {
            const { result, rerender } = renderDraft();
            act(() => result.current.change(group, value));
            act(() => result.current.save());
            rerender({ ...SAVED, [group]: value });
            answer('accepted', info);

            expect(result.current.state).toEqual({
                phase: 'saved',
                plan: 'rebuilding',
            });
        },
    );

    it('stops at the first refusal, keeps what did not save, and tries only that again', () => {
        const { result, rerender } = renderDraft();
        act(() => result.current.change('notifications', MUTED));
        act(() => result.current.change('zones', HIGHER_MAX));
        act(() => result.current.change('training', EXPERIENCED));
        act(() => result.current.save());
        rerender({ ...SAVED, notifications: MUTED });
        answer('accepted');
        answer('refused');

        expect(sentUrls()).toEqual([
            '/profile/notifications',
            '/settings/zones',
        ]);
        expect(result.current.state).toEqual({ phase: 'failed' });
        expect(result.current.count).toBe(2);
        expect(result.current.values.zones).toEqual(HIGHER_MAX);

        act(() => result.current.save());
        expect(sentUrls().slice(2)).toEqual(['/settings/zones']);
    });

    it('keeps the page instead of showing the server error over it', () => {
        const { result } = renderDraft();
        act(() => result.current.change('notifications', MUTED));
        act(() => result.current.save());

        const options = vi.mocked(router).patch.mock.lastCall?.[2];
        expect(options?.onHttpException?.({} as never)).toBe(false);
    });

    it('ignores a second save while the first is out', () => {
        const { result } = renderDraft();
        act(() => result.current.change('notifications', MUTED));
        act(() => result.current.save());
        act(() => result.current.save());

        expect(router.patch).toHaveBeenCalledOnce();
    });

    it('keeps a change made while the save was out', () => {
        const { result, rerender } = renderDraft();
        act(() => result.current.change('notifications', MUTED));
        act(() => result.current.save());

        const both = { ...MUTED, push_enabled: false };
        act(() => result.current.change('notifications', both));
        expect(result.current.state.phase).toBe('saving');
        rerender({ ...SAVED, notifications: MUTED });
        answer('accepted');

        expect(result.current.values.notifications).toEqual(both);
        expect(result.current.count).toBe(1);
    });

    it('shows a demo visitor the notice and keeps the change', () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) }, flash: {} });
        const { result } = renderDraft();
        act(() => result.current.change('notifications', MUTED));
        act(() => result.current.save());

        expect(result.current.demoOpen).toBe(true);
        expect(router.patch).not.toHaveBeenCalled();
        expect(result.current.count).toBe(1);
        expect(result.current.state).toEqual({ phase: 'editing' });
    });
});
