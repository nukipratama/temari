import { usePoll } from '@inertiajs/react';
import { useEffect } from 'react';

import type { StravaSyncState } from '@/types/inertia';

import StravaSyncButton from '@/components/StravaSyncButton';
import EffortHero from '@/components/temari/EffortHero';
import { useSharedProps } from '@/hooks/useSharedProps';

const VOICE: Record<StravaSyncState, string> = {
    disconnected: 'connect Strava first. i read your runs straight from there.',
    revoked:
        "your Strava connection isn't active anymore. reconnect so i can read new runs.",
    syncing:
        "your runs are on their way from Strava. i'll read the first one the moment it lands.",
    failed: "that sync didn't make it through. give it another go.",
    ready: 'no runs yet. the first one gives me something to compare.',
};

const HOME_PROPS = ['hasRuns', 'stravaSync'];

/** A page before the first run: the hero alone, with the one step that brings a run in. */
export default function EmptyRunsState({
    reloadProps = HOME_PROPS,
}: Readonly<{
    /** What to ask the server for while a sync runs, `stravaSync` included. */
    reloadProps?: string[];
}>) {
    const { stravaSync } = useSharedProps();
    const state: StravaSyncState = stravaSync?.state ?? 'disconnected';
    const isSyncing = state === 'syncing';

    // Post-connect backfill runs server-side with no push channel back to the
    // client, so this is the only way the first card lands without a manual
    // reload. Stops the moment `stravaSync.state` flips off `syncing`.
    const { start, stop } = usePoll(
        7000,
        { only: reloadProps },
        { autoStart: false },
    );

    useEffect(() => {
        if (isSyncing) {
            start();
        } else {
            stop();
        }
    }, [isSyncing, start, stop]);

    return (
        <EffortHero
            tone="rest"
            day={null}
            week={null}
            pose={isSyncing ? 'thinking' : 'sleepy'}
            voice={VOICE[state]}
            action={
                !isSyncing && <StravaSyncButton state={state} tone="horizon" />
            }
        />
    );
}
