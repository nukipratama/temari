import { router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { defined } from '@/test/defined';
import { back, settle } from '@/test/overlayHistory';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import Settings from './Index';

preloadIslands(nudgeDialog);

const prefs = {
    notifications_enabled: false,
    briefing_push_enabled: true,
    briefing_push_minute: null,
    telegram_enabled: true,
    push_enabled: true,
};

const MANUAL_ZONES = {
    profile: {
        max_hr: 200,
        resting_hr: 48,
        hr_zones: {
            Z1: { lo: 122, hi: 143 },
            Z2: { lo: 143, hi: 160 },
            Z3: { lo: 160, hi: 175 },
            Z4: { lo: 175, hi: 185 },
            Z5: { lo: 185, hi: 999 },
        },
        optimal_cadence_spm: 172,
    },
    source: 'manual' as const,
    stravaSyncedLabel: null,
    canSyncFromStrava: false,
};

const open = (title: RegExp) =>
    fireEvent.click(screen.getByRole('button', { name: title }));

const bar = () => screen.queryByRole('region', { name: 'unsaved changes' });

afterEach(settle);

beforeEach(() => {
    localStorage.clear();
    vi.mocked(router.patch).mockReset();
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
    });
});

describe('Settings', () => {
    it('closes with the running build, as plain text', () => {
        render(<Settings build="v0.8.0 · eaca792" />);

        const line = screen.getByText('v0.8.0 · eaca792');
        expect(line.closest('a, button')).toBeNull();
    });

    it('draws no build line without one', () => {
        const { rerender } = render(<Settings build="v0.8.0 · eaca792" />);
        const line = screen.getByText('v0.8.0 · eaca792');

        rerender(<Settings build={null} />);

        expect(line).not.toBeInTheDocument();
    });

    it('shows nothing about an AI pause, since it renders no narration', () => {
        setMockPage({ auth: { user: makeUser() }, aiPaused: true });

        render(Settings.layout(<Settings />));

        expect(
            screen.queryByText(/catching our breath/),
        ).not.toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        render(<Settings />);

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'tune it your way.',
        );
    });

    it('never skips a heading level down the page', () => {
        render(<Settings />);

        const levels = screen
            .getAllByRole('heading')
            .map((heading) => Number(heading.tagName.slice(1)));

        expect(levels[0]).toBe(1);
        levels.slice(1).forEach((level, index) => {
            expect(level - defined(levels[index])).toBeLessThanOrEqual(1);
        });
    });

    it('groups every setting into three cards of closed rows', () => {
        render(<Settings />);

        for (const name of ['your running', 'the app', 'you']) {
            expect(
                screen.getByRole('heading', { level: 2, name }),
            ).toBeInTheDocument();
        }
        expect(
            screen
                .getAllByRole('heading', { level: 3 })
                .map((heading) => within(heading).getByRole('button')),
        ).toSatisfy((rows: HTMLElement[]) =>
            rows.every((row) => row.getAttribute('aria-expanded') === 'false'),
        );
        expect(
            screen
                .getAllByRole('heading', { level: 3 })
                .map(
                    (heading) =>
                        heading.querySelector('.type-body')?.textContent,
                ),
        ).toEqual([
            'training days',
            'heart-rate zones',
            'your watch',
            'notifications',
            'light or dark',
            'your data',
            'account',
        ]);
    });

    it('states on each row what is saved', () => {
        render(
            <Settings
                notificationPrefs={prefs}
                trainingPreferences={{
                    experience_level: null,
                    sessions_per_week: 4,
                    run_days: [1, 3, 5, 6],
                    long_run_day: 6,
                }}
            />,
        );

        for (const line of [
            '4x a week · long run Sunday',
            'max 180 · estimated',
            'intervals.icu · not connected',
            'off',
            'follows your device',
        ]) {
            expect(screen.getByText(line)).toBeInTheDocument();
        }
    });

    it('reaches each control by opening its row', () => {
        render(
            <Settings dataUse={{ headline: 'x', points: ['One point.'] }} />,
        );

        open(/training days/);
        open(/heart-rate zones/);
        open(/your watch/);
        open(/notifications/);
        open(/light or dark/);
        open(/your data/);
        open(/account/);

        expect(screen.getByRole('button', { name: '4x' })).toBeInTheDocument();
        expect(screen.getByLabelText('max HR')).toHaveValue(180);
        expect(screen.getByLabelText('athlete ID')).toBeInTheDocument();
        expect(
            screen.getByRole('switch', { name: 'keep me posted' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'dark' }),
        ).toBeInTheDocument();
        expect(screen.getByText('One point.')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: /privacy policy/ }),
        ).toHaveAttribute('href', '/privacy');
        expect(
            screen.getByRole('button', { name: 'delete account' }),
        ).toBeInTheDocument();
    });

    it('opens the zones on the profile the server supplied', () => {
        render(<Settings hrZones={MANUAL_ZONES} />);
        open(/heart-rate zones/);

        expect(screen.getByText('max 200 · set by you')).toBeInTheDocument();
        expect(screen.getByLabelText('max HR')).toHaveValue(200);
        expect(screen.getByLabelText('resting HR')).toHaveValue(48);
        expect(screen.getByTestId('zone-Z3-lo')).toHaveValue(160);
    });

    it('opens notifications on the saved switches and the Telegram link', () => {
        render(
            <Settings
                notificationPrefs={prefs}
                telegram={{
                    connected: true,
                    username: 'ada_runs',
                    connect_url: null,
                }}
            />,
        );
        open(/notifications/);

        expect(
            screen.getByRole('switch', { name: 'keep me posted' }),
        ).toHaveAttribute('aria-checked', 'false');
        expect(screen.getByText('active · @ada_runs')).toBeInTheDocument();
    });

    it('opens light or dark on the choice stored on the device', () => {
        localStorage.setItem('temari-theme', 'light');
        render(<Settings />);
        open(/light or dark/);

        expect(screen.getByRole('button', { name: 'light' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('has nothing to save when a time snaps back to the saved one', () => {
        render(
            <Settings
                notificationPrefs={{
                    ...prefs,
                    notifications_enabled: true,
                    briefing_push_minute: 300,
                }}
            />,
        );
        open(/notifications/);
        const field = screen.getByLabelText('send the morning briefing at');

        fireEvent.change(field, { target: { value: '05:10' } });
        expect(bar()).toHaveTextContent('1 change');

        fireEvent.blur(field);
        expect(field).toHaveValue('05:00');
        expect(bar()).not.toBeInTheDocument();
    });

    it('opens the watch row by itself when its key stopped working', () => {
        render(
            <Settings
                intervalsIcu={{
                    connected: true,
                    athlete_id: 'i1',
                    broken: true,
                }}
            />,
        );

        expect(
            screen.getByText('intervals.icu · needs a new key'),
        ).toBeInTheDocument();
        expect(screen.getByLabelText(/^API key/)).toBeVisible();
    });

    it('holds a change in the bar, keeps it when the row closes, and undoes it', () => {
        render(<Settings notificationPrefs={prefs} />);
        expect(bar()).not.toBeInTheDocument();
        open(/notifications/);

        const toggle = () =>
            screen.getByRole('switch', { name: 'keep me posted' });
        fireEvent.click(toggle());
        expect(toggle()).toHaveAttribute('aria-checked', 'true');
        expect(bar()).toHaveTextContent('1 change');
        expect(screen.getByText('not saved yet')).toBeInTheDocument();
        expect(router.patch).not.toHaveBeenCalled();

        open(/notifications/);
        expect(bar()).toHaveTextContent('1 change');
        open(/notifications/);
        expect(toggle()).toHaveAttribute('aria-checked', 'true');

        fireEvent.click(screen.getByRole('button', { name: 'undo' }));
        expect(toggle()).toHaveAttribute('aria-checked', 'false');
        expect(bar()).not.toBeInTheDocument();
    });

    it('asks before Back drops a change', async () => {
        render(<Settings />);
        open(/light or dark/);
        fireEvent.click(screen.getByRole('button', { name: 'dark' }));

        await back();
        const dialog = await screen.findByRole('dialog', {
            name: 'leave without saving?',
        });
        expect(dialog).toHaveTextContent("1 change isn't saved.");

        fireEvent.click(
            within(dialog).getByRole('button', { name: 'keep editing' }),
        );
        await settle();
        expect(bar()).toHaveTextContent('1 change');
    });

    it('asks before logging out drops a change', async () => {
        vi.mocked(router.post).mockReset();
        render(<Settings />);
        open(/light or dark/);
        open(/account/);
        fireEvent.click(screen.getByRole('button', { name: 'dark' }));

        fireEvent.click(screen.getByRole('button', { name: 'log out' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'leave without saving?',
        });
        expect(router.post).not.toHaveBeenCalled();

        fireEvent.click(within(dialog).getByRole('button', { name: 'leave' }));
        await settle();
        expect(router.post).toHaveBeenCalledWith('/logout', {});
    });

    it('shows a demo visitor the notice instead of saving', async () => {
        setMockPage({
            auth: { user: makeUser({ is_demo: true }) },
            flash: {},
            demoLoginEnabled: false,
        });
        render(<Settings notificationPrefs={prefs} />);
        open(/notifications/);
        fireEvent.click(screen.getByRole('switch', { name: 'keep me posted' }));

        fireEvent.click(screen.getByRole('button', { name: 'save' }));

        expect(await screen.findByRole('dialog')).toBeInTheDocument();
        expect(router.patch).not.toHaveBeenCalled();
        expect(document.querySelector('[data-save-bar]')).toHaveTextContent(
            '1 change',
        );

        fireEvent.click(screen.getByRole('button', { name: 'not now' }));
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
    });

    it('drops unsaved zone edits once the server has replaced the zones', async () => {
        vi.mocked(router.delete).mockReset();
        render(<Settings hrZones={MANUAL_ZONES} />);
        open(/heart-rate zones/);
        fireEvent.change(screen.getByLabelText('max HR'), {
            target: { value: '195' },
        });
        expect(bar()).toHaveTextContent('rebuilds your plan');

        fireEvent.click(
            screen.getByRole('button', { name: 'reset to default' }),
        );
        fireEvent.click(
            await screen.findByRole('button', { name: 'reset zones' }),
        );
        const options = vi.mocked(router).delete.mock.calls[0]?.[1];
        act(() => void options?.onSuccess?.({} as never));

        expect(bar()).not.toBeInTheDocument();
        expect(screen.getByLabelText('max HR')).toHaveValue(200);
    });

    it('has no back link of its own, since the top bar has one', () => {
        const { container } = render(<Settings />);

        expect(container.querySelector('[data-icon="ArrowLeft"]')).toBeNull();
    });

    it('renders no in-page Me nav — the topbar chrome replaces it', () => {
        render(<Settings />);
        expect(
            screen.queryByRole('link', { name: 'Profile' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Accessories' }),
        ).not.toBeInTheDocument();
    });
});
