import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { type TelegramPayload } from '@/components/settings/TelegramPanel';
import { type NotificationPrefs } from '@/lib/settingsDraft';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import NotificationPrefsPanel, {
    notificationsSummary,
} from './NotificationPrefsPanel';

preloadIslands(nudgeDialog);

const telegram = {
    connected: false,
    username: null,
    connect_url: null,
};

const prefs: NotificationPrefs = {
    notifications_enabled: false,
    briefing_push_enabled: true,
    briefing_push_minute: null,
    telegram_enabled: true,
    push_enabled: true,
};

function renderPanel(
    overrides: Partial<NotificationPrefs> = {},
    testCooldownSeconds: number | null = null,
    telegramLink: TelegramPayload = telegram,
) {
    const onChange = vi.fn();
    render(
        <NotificationPrefsPanel
            value={{ ...prefs, ...overrides }}
            onChange={onChange}
            telegram={telegramLink}
            testCooldownSeconds={testCooldownSeconds}
        />,
    );

    return onChange;
}

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
    });
});

describe('NotificationPrefsPanel', () => {
    it('groups the notification settings by what and where', () => {
        renderPanel();
        expect(screen.getByText('what gets sent')).toBeInTheDocument();
        expect(screen.getByText('where it goes')).toBeInTheDocument();
    });

    // The mute switches say "Send run notifications to Telegram" nowhere near
    // their real scope: maintainer alerts and bot replies bypass them entirely.
    // The group states that out loud so the toggle is not writing a cheque the
    // code will not honour. See MaintainerAlerter.
    it('scopes the channel mutes to run notifications and says how to keep only one', () => {
        renderPanel();
        expect(
            screen.getByText(
                'Telegram and push each get every run notification: mute one to keep the other. system alerts and bot replies still arrive.',
            ),
        ).toBeInTheDocument();
    });

    // The streak nudge had no toggle of its own and silently rode along on
    // "weekly recap"; the master switch names it so the coupling is visible.
    it.each([
        'post-run, weekly and monthly recaps',
        'your morning briefing',
        'a quicker race time',
        'an all-out trial check',
        'a warning when easy runs run too hard',
        'plan changes',
        'race heads-ups and check-ins',
        'streak nudges',
    ])('names %s among what the master switch sends', (named) => {
        renderPanel();
        expect(screen.getByText(new RegExp(named))).toBeInTheDocument();
    });

    it('hands over every preference when the master switch is flipped, and sends nothing', () => {
        vi.mocked(router.patch).mockReset();
        const onChange = renderPanel();

        fireEvent.click(screen.getByRole('switch', { name: 'keep me posted' }));

        expect(onChange).toHaveBeenCalledExactlyOnceWith({
            ...prefs,
            notifications_enabled: true,
        });
        expect(router.patch).not.toHaveBeenCalled();
    });

    it('greys out the briefing controls while the master switch is off', () => {
        renderPanel();

        expect(
            screen.getByRole('switch', { name: 'morning briefing' }),
        ).toBeDisabled();
        expect(
            screen.getByLabelText('send the morning briefing at'),
        ).toBeDisabled();
    });

    it('hands over the briefing switch and its time', () => {
        const on = { ...prefs, notifications_enabled: true };
        const onChange = renderPanel({ notifications_enabled: true });

        fireEvent.click(
            screen.getByRole('switch', { name: 'morning briefing' }),
        );
        expect(onChange).toHaveBeenLastCalledWith({
            ...on,
            briefing_push_enabled: false,
        });

        fireEvent.change(
            screen.getByLabelText('send the morning briefing at'),
            { target: { value: '05:30' } },
        );
        expect(onChange).toHaveBeenLastCalledWith({
            ...on,
            briefing_push_minute: 330,
        });
    });

    it('greys out the time while the briefing itself is off', () => {
        renderPanel({
            notifications_enabled: true,
            briefing_push_enabled: false,
        });

        expect(
            screen.getByLabelText('send the morning briefing at'),
        ).toBeDisabled();
    });

    it('says why a time in the quiet hours cannot be saved', () => {
        renderPanel({
            notifications_enabled: true,
            briefing_push_minute: 22 * 60 + 30,
        });

        expect(screen.getByRole('alert')).toHaveTextContent(
            'needs to be before 22:00',
        );
    });

    it.each([
        { notifications_enabled: false },
        { notifications_enabled: true, briefing_push_enabled: false },
    ])('keeps a refused time open to correct with %o', (off) => {
        const onChange = renderPanel({
            ...off,
            briefing_push_minute: 22 * 60 + 30,
        });

        expect(
            screen.getByLabelText('send the morning briefing at'),
        ).toBeEnabled();
        fireEvent.click(screen.getByRole('button', { name: 'clear' }));
        expect(onChange).toHaveBeenCalledExactlyOnceWith({
            ...prefs,
            ...off,
            briefing_push_minute: null,
        });
    });

    it('hands over a muted Telegram with every other preference', () => {
        const onChange = renderPanel({}, null, {
            connected: true,
            username: 'ada_runs',
            connect_url: null,
        });

        fireEvent.click(
            screen.getByRole('switch', {
                name: 'send run notifications to Telegram',
            }),
        );

        expect(onChange).toHaveBeenCalledExactlyOnceWith({
            ...prefs,
            telegram_enabled: false,
        });
    });

    it('passes the cooldown on to the test button', () => {
        renderPanel({}, 45);

        expect(
            screen.getByRole('button', {
                name: /Wait .* before sending a test notification/,
            }),
        ).toBeDisabled();
    });

    it('opens the demo notice instead of sending a test for a demo user', async () => {
        setMockPage({
            auth: { user: makeUser({ is_demo: true }) },
            flash: {},
            demoLoginEnabled: false,
        });
        vi.mocked(router.post).mockReset();
        renderPanel();

        fireEvent.click(
            screen.getByRole('button', { name: /test notification/ }),
        );

        expect(router.post).not.toHaveBeenCalled();
        expect(
            await screen.findByText("Telegram's taking a break for now"),
        ).toBeInTheDocument();
    });
});

describe('notificationsSummary', () => {
    it.each([
        [{ notifications_enabled: false }, 'off'],
        [{ notifications_enabled: true }, 'on · morning briefing too'],
        [{ notifications_enabled: true, briefing_push_enabled: false }, 'on'],
    ])('says what is saved', (overrides, summary) => {
        expect(notificationsSummary({ ...prefs, ...overrides })).toBe(summary);
    });
});
