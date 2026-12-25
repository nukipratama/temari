import { Bell, Sunrise } from 'lucide-react';
import { type ReactNode } from 'react';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import PushNotificationToggle from '@/components/PushNotificationToggle';
import BriefingSendTime from '@/components/settings/BriefingSendTime';
import TelegramPanel, {
    type TelegramPayload,
} from '@/components/settings/TelegramPanel';
import TestSendButton from '@/components/settings/TestSendButton';
import SettingsRow from '@/components/ui/SettingsRow';
import Toggle from '@/components/ui/Switch';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import {
    briefingTimeProblem,
    type NotificationPrefs,
} from '@/lib/settingsDraft';

export function notificationsSummary(prefs: NotificationPrefs): string {
    if (!prefs.notifications_enabled) {
        return 'off';
    }

    return prefs.briefing_push_enabled ? 'on · morning briefing too' : 'on';
}

export default function NotificationPrefsPanel({
    value,
    onChange,
    telegram,
    testCooldownSeconds,
}: Readonly<{
    value: NotificationPrefs;
    onChange: (value: NotificationPrefs) => void;
    telegram: TelegramPayload;
    testCooldownSeconds: number | null;
}>) {
    const { open, setOpen, guard } = useDemoGuard();
    const timeProblem = briefingTimeProblem(value);
    const set = (part: Partial<NotificationPrefs>) =>
        onChange({ ...value, ...part });

    return (
        <div className="flex flex-col gap-6">
            <div>
                <GroupLabel>what gets sent</GroupLabel>
                {/* One switch, not three. Per-type toggles asked the user to
                    curate a list they never wanted to curate, and the streak
                    nudge had no toggle of its own at all, so it silently rode
                    along on "weekly recap". Naming everything here is what
                    makes that coupling honest. The briefing is the one
                    exception: it goes out on a clock, not after an event, so
                    its timing is the athlete's to tune. */}
                <div className="flex flex-col">
                    <SettingsRow
                        icon={Bell}
                        label="keep me posted"
                        description="post-run, weekly and monthly recaps, your morning briefing, a quicker race time, an all-out trial check, a warning when easy runs run too hard, plan changes, race heads-ups and check-ins, and streak nudges."
                        control={
                            <Toggle
                                label="keep me posted"
                                checked={value.notifications_enabled}
                                onChange={(on) =>
                                    set({ notifications_enabled: on })
                                }
                            />
                        }
                    />
                    <SettingsRow
                        icon={Sunrise}
                        label="morning briefing"
                        description="an hour before your usual run"
                        control={
                            <Toggle
                                label="morning briefing"
                                checked={value.briefing_push_enabled}
                                onChange={(on) =>
                                    set({ briefing_push_enabled: on })
                                }
                                disabled={!value.notifications_enabled}
                            />
                        }
                    />
                    <BriefingSendTime
                        minute={value.briefing_push_minute}
                        disabled={
                            timeProblem === null &&
                            (!value.notifications_enabled ||
                                !value.briefing_push_enabled)
                        }
                        problem={timeProblem}
                        onChange={(minute) =>
                            set({ briefing_push_minute: minute })
                        }
                    />
                </div>
            </div>

            <div>
                <GroupLabel>where it goes</GroupLabel>
                {/* Scoped on purpose: these switches govern the run notifications
                    above them, not everything the app can send. Maintainer alerts
                    (dead-lettered AI blocks, generation pauses) go straight to
                    admin Telegram chats without touching preferences, and the bot
                    still replies to /start and /stop. See MaintainerAlerter. */}
                <p className="type-label mb-2 text-text-3">
                    Telegram and push each get every run notification: mute one
                    to keep the other. system alerts and bot replies still
                    arrive.
                </p>
                <div className="flex flex-col">
                    <TelegramPanel
                        telegram={telegram}
                        muted={!value.telegram_enabled}
                        onMuteChange={(muted) =>
                            set({ telegram_enabled: !muted })
                        }
                    />
                    <PushNotificationToggle
                        muted={!value.push_enabled}
                        onMuteChange={(muted) => set({ push_enabled: !muted })}
                    />
                </div>
                {/* Lives with the channels rather than the types: what it proves
                    is that a channel can reach you, not that a type is on. */}
                <div className="mt-4">
                    <TestSendButton
                        cooldownSeconds={testCooldownSeconds}
                        guard={guard}
                    />
                </div>
            </div>

            <DemoBlockedModal open={open} onClose={() => setOpen(false)} />
        </div>
    );
}

function GroupLabel({ children }: Readonly<{ children: ReactNode }>) {
    return <h4 className="type-label mb-1 text-text-2">{children}</h4>;
}
