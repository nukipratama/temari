import { router } from '@inertiajs/react';
import { Unlink, Watch } from 'lucide-react';
import { useState } from 'react';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import IntervalsIcuConnectForm from '@/components/settings/IntervalsIcuConnectForm';
import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import SettingsDisconnectLink from '@/components/ui/SettingsDisconnectLink';
import SettingsRow from '@/components/ui/SettingsRow';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import { showToast } from '@/hooks/useToast';

export interface IntervalsIcuPayload {
    connected: boolean;
    athlete_id: string | null;
    broken: boolean;
}

export const INTERVALS_ICU_DEMO_BLOCKED = {
    title: 'intervals.icu stays unplugged in the demo',
    body: 'this is the shared demo, so it has no watch to send runs to. sign in with your own Strava to connect intervals.icu.',
} as const;

function description(intervalsIcu: IntervalsIcuPayload): string {
    if (!intervalsIcu.connected) {
        return 'send your next run to your watch.';
    }
    if (intervalsIcu.broken) {
        return 'your key stopped working · reconnect to keep sending runs.';
    }
    return `connected · athlete ${intervalsIcu.athlete_id}`;
}

/** The row's one line, before it is opened. */
export function watchSummary({
    connected,
    broken,
}: IntervalsIcuPayload): string {
    if (broken) {
        return 'intervals.icu · needs a new key';
    }

    return connected
        ? 'intervals.icu · connected'
        : 'intervals.icu · not connected';
}

export default function IntervalsIcuPanel({
    intervalsIcu,
}: Readonly<{ intervalsIcu: IntervalsIcuPayload }>) {
    const [confirmingDisconnect, setConfirmingDisconnect] = useState(false);
    const {
        isDemo,
        open: demoOpen,
        setOpen: setDemoOpen,
        guard,
    } = useDemoGuard();
    const healthy = intervalsIcu.connected && !intervalsIcu.broken;

    return (
        <>
            <SettingsRow
                icon={Watch}
                label="intervals.icu"
                description={description(intervalsIcu)}
                {...(!healthy && isDemo
                    ? { onClick: () => setDemoOpen(true) }
                    : { control: <span aria-hidden /> })}
            />

            {intervalsIcu.connected && (
                <div className="-mt-1 pl-11">
                    <SettingsDisconnectLink
                        onClick={() =>
                            guard(() => setConfirmingDisconnect(true))
                        }
                    />
                </div>
            )}

            <TemariNudgeModal
                open={confirmingDisconnect}
                onClose={() => setConfirmingDisconnect(false)}
                pose="concerned"
                title="disconnect intervals.icu?"
                body="your planned runs stop going to your watch. connecting again takes your API key."
                primaryLabel="disconnect"
                primaryIcon={Unlink}
                primaryTone="danger"
                onPrimary={() => {
                    setConfirmingDisconnect(false);
                    router.delete('/settings/intervals-icu', {
                        preserveScroll: true,
                        onSuccess: () =>
                            showToast('intervals.icu disconnected'),
                    });
                }}
            />

            {!healthy && !isDemo && (
                <IntervalsIcuConnectForm
                    athleteId={intervalsIcu.athlete_id ?? ''}
                />
            )}

            <DemoBlockedModal
                open={demoOpen}
                onClose={() => setDemoOpen(false)}
                title={INTERVALS_ICU_DEMO_BLOCKED.title}
                body={INTERVALS_ICU_DEMO_BLOCKED.body}
            />
        </>
    );
}
