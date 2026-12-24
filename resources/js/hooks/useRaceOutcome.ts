import { router } from '@inertiajs/react';
import { useState } from 'react';

import { useDemoGuard } from '@/hooks/useDemoGuard';

export interface RaceOutcomeActions {
    processing: boolean;
    /** Goes up with each saved answer. */
    saves: number;
    confirmRun: (activityId: number) => void;
    saveTime: (finishTimeSec: number) => void;
    didNotRun: () => void;
    demoBlocked: boolean;
    closeDemoBlocked: () => void;
}

/** What the athlete can answer about a race that has passed; any answer can be changed later. */
export function useRaceOutcome(raceId: number): RaceOutcomeActions {
    const [processing, setProcessing] = useState(false);
    const [saves, setSaves] = useState(0);
    const { open, setOpen, guard } = useDemoGuard();

    const post = (payload: Record<string, number | string>) => {
        guard(() =>
            router.post(`/race/${raceId}/outcome`, payload, {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onSuccess: () => setSaves((count) => count + 1),
                onFinish: () => setProcessing(false),
            }),
        );
    };

    return {
        processing,
        saves,
        confirmRun: (activityId) =>
            post({ outcome: 'confirmed', activity_id: activityId }),
        saveTime: (finishTimeSec) =>
            post({ outcome: 'confirmed', finish_time_sec: finishTimeSec }),
        didNotRun: () => post({ outcome: 'did_not_run' }),
        demoBlocked: open,
        closeDemoBlocked: () => setOpen(false),
    };
}
