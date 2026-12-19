import { tapIsland } from '@/lib/lazyIsland';

import type { TemariNudgeModalProps } from './TemariNudgeDialog';

const TemariNudgeDialog = tapIsland(() => import('./TemariNudgeDialog'));

/**
 * Temari's soft "front door" modal: a calm nudge (not a celebration) with a
 * title, a short body, and a primary + dismiss CTA. Backs
 * {@see DemoBlockedModal} and the destructive confirmations. The dialog and
 * Base UI under it load on the first open, so the pages that offer one keep
 * them off their first paint; once loaded it stays mounted to animate out.
 */
export default function TemariNudgeModal(
    props: Readonly<TemariNudgeModalProps>,
) {
    return (
        <TemariNudgeDialog
            asked={props.open}
            onDownloadFailed={props.onClose}
            {...props}
        />
    );
}
