import { Head } from '@inertiajs/react';
import {
    Bell,
    CalendarDays,
    HeartPulse,
    LogOut,
    ShieldCheck,
    SunMoon,
    UserRound,
    Watch,
} from 'lucide-react';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import AccountActions from '@/components/settings/AccountActions';
import AppearanceCard, {
    themeSummary,
} from '@/components/settings/AppearanceCard';
import DataUseList from '@/components/settings/DataUseList';
import HrZonesPanel, {
    type HrZonesPayload,
    zonesSummary,
    zoneValues,
} from '@/components/settings/HrZonesPanel';
import InstallAppSection from '@/components/settings/InstallAppSection';
import IntervalsIcuPanel, {
    type IntervalsIcuPayload,
    watchSummary,
} from '@/components/settings/IntervalsIcuPanel';
import LegalLinks from '@/components/settings/LegalLinks';
import NotificationPrefsPanel, {
    notificationsSummary,
} from '@/components/settings/NotificationPrefsPanel';
import SaveBar from '@/components/settings/SaveBar';
import SettingsGroupRow from '@/components/settings/SettingsGroupRow';
import { type TelegramPayload } from '@/components/settings/TelegramPanel';
import TrainingPreferencesCard, {
    trainingSummary,
} from '@/components/settings/TrainingPreferencesCard';
import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import PageHero from '@/components/ui/PageHero';
import { useLeaveGuard } from '@/hooks/useLeaveGuard';
import { appLayout } from '@/layouts/appLayout';
import {
    type NotificationPrefs,
    type TrainingPreferences,
} from '@/lib/settingsDraft';

import { useSettingsDraft } from './useSettingsDraft';

interface SettingsProps {
    dataUse?: { headline: string; points: string[] };
    telegram?: TelegramPayload;
    intervalsIcu?: IntervalsIcuPayload;
    notificationPrefs?: NotificationPrefs;
    /** Seconds left on the test-send cooldown, or null when it is not cooling. */
    testCooldownSeconds?: number | null;
    hrZones?: HrZonesPayload;
    trainingPreferences?: TrainingPreferences;
    /** The running release and commit; null outside a deployed image. */
    build?: string | null;
}

const TELEGRAM_DEFAULT: TelegramPayload = {
    connected: false,
    username: null,
    connect_url: null,
};

const INTERVALS_ICU_DEFAULT: IntervalsIcuPayload = {
    connected: false,
    athlete_id: null,
    broken: false,
};

const PREFS_DEFAULT: NotificationPrefs = {
    notifications_enabled: true,
    briefing_push_enabled: true,
    briefing_push_minute: null,
    telegram_enabled: true,
    push_enabled: true,
};

// Mirrors config('runner.php')'s single-user defaults, the same fallback
// SettingsController hands back for a user with no RunnerProfile row.
const HR_ZONES_DEFAULT: HrZonesPayload = {
    profile: {
        max_hr: 180,
        resting_hr: 55,
        hr_zones: {
            Z1: { lo: 116, hi: 138 },
            Z2: { lo: 138, hi: 154 },
            Z3: { lo: 154, hi: 168 },
            Z4: { lo: 168, hi: 176 },
            Z5: { lo: 176, hi: 999 },
        },
        optimal_cadence_spm: 170,
    },
    source: 'default',
    stravaSyncedLabel: null,
    canSyncFromStrava: false,
};

const TRAINING_PREFERENCES_DEFAULT: TrainingPreferences = {
    experience_level: null,
    sessions_per_week: null,
    run_days: null,
    long_run_day: null,
};

/** Three cards of rows that state what is saved and open in place, with one bar that saves every change. */
export default function Settings({
    dataUse,
    telegram = TELEGRAM_DEFAULT,
    intervalsIcu = INTERVALS_ICU_DEFAULT,
    notificationPrefs = PREFS_DEFAULT,
    testCooldownSeconds = null,
    hrZones = HR_ZONES_DEFAULT,
    trainingPreferences = TRAINING_PREFERENCES_DEFAULT,
    build = null,
}: Readonly<SettingsProps>) {
    const draft = useSettingsDraft({
        notifications: notificationPrefs,
        training: trainingPreferences,
        zones: zoneValues(hrZones),
    });
    const { values, changes } = draft;
    const guard = useLeaveGuard(draft.count > 0, '/profile');

    return (
        <>
            <Head title="Settings" />
            <PageContainer className="flex flex-col gap-4">
                <PageHero size="quote-lg" italic>
                    tune it your way.
                </PageHero>

                <Card>
                    <h2 className="type-title mb-1">your running</h2>
                    <SettingsGroupRow
                        icon={CalendarDays}
                        title="training days"
                        detail={trainingSummary(trainingPreferences)}
                        unsaved={changes.training > 0}
                    >
                        <TrainingPreferencesCard
                            value={values.training}
                            onChange={(value) =>
                                draft.change('training', value)
                            }
                        />
                    </SettingsGroupRow>
                    <SettingsGroupRow
                        icon={HeartPulse}
                        title="heart-rate zones"
                        detail={zonesSummary(hrZones)}
                        unsaved={changes.zones > 0}
                    >
                        <HrZonesPanel
                            hrZones={hrZones}
                            value={values.zones}
                            onChange={(value) => draft.change('zones', value)}
                            onReplaced={() => draft.discard('zones')}
                        />
                    </SettingsGroupRow>
                    <SettingsGroupRow
                        icon={Watch}
                        title="your watch"
                        detail={watchSummary(intervalsIcu)}
                        defaultOpen={intervalsIcu.broken}
                    >
                        <IntervalsIcuPanel intervalsIcu={intervalsIcu} />
                    </SettingsGroupRow>
                </Card>

                <Card>
                    <h2 className="type-title mb-1">the app</h2>
                    <SettingsGroupRow
                        icon={Bell}
                        title="notifications"
                        detail={notificationsSummary(notificationPrefs)}
                        unsaved={changes.notifications > 0}
                    >
                        <NotificationPrefsPanel
                            value={values.notifications}
                            onChange={(value) =>
                                draft.change('notifications', value)
                            }
                            telegram={telegram}
                            testCooldownSeconds={testCooldownSeconds}
                        />
                    </SettingsGroupRow>
                    <SettingsGroupRow
                        icon={SunMoon}
                        title="light or dark"
                        detail={themeSummary(draft.savedTheme)}
                        unsaved={changes.theme > 0}
                    >
                        <AppearanceCard
                            value={values.theme}
                            onChange={(value) => draft.change('theme', value)}
                        />
                    </SettingsGroupRow>
                    <InstallAppSection />
                </Card>

                <Card>
                    <h2 className="type-title mb-1">you</h2>
                    <SettingsGroupRow
                        icon={ShieldCheck}
                        title="your data"
                        detail="what temari reads, terms, privacy"
                    >
                        {dataUse && <DataUseList points={dataUse.points} />}
                        <div className="mt-3">
                            <LegalLinks />
                        </div>
                    </SettingsGroupRow>
                    <SettingsGroupRow
                        icon={UserRound}
                        title="account"
                        detail="log out, delete account"
                    >
                        <AccountActions confirmLeave={guard.confirmLeave} />
                    </SettingsGroupRow>
                </Card>
                {build && (
                    <p className="text-center text-xs text-text-3 tabular-nums">
                        {build}
                    </p>
                )}
            </PageContainer>

            <SaveBar
                count={draft.count}
                problem={draft.problem}
                rebuildsPlan={draft.rebuildsPlan}
                state={draft.state}
                onUndo={draft.undo}
                onSave={draft.save}
            />
            {draft.count > 0 && <div aria-hidden className="h-24" />}
            <TemariNudgeModal
                open={guard.asking}
                onClose={guard.stay}
                pose="concerned"
                title="leave without saving?"
                body={
                    draft.count === 1
                        ? "1 change isn't saved. leaving drops it."
                        : `${draft.count} changes aren't saved. leaving drops them.`
                }
                primaryLabel="leave"
                primaryIcon={LogOut}
                primaryTone="danger"
                secondaryLabel="keep editing"
                onPrimary={guard.leave}
            />
            <DemoBlockedModal
                open={draft.demoOpen}
                onClose={() => draft.setDemoOpen(false)}
            />
        </>
    );
}

Settings.layout = appLayout;
