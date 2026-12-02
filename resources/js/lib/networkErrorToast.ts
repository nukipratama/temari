import type { router as inertiaRouter } from '@inertiajs/react';

import { showToast } from '@/hooks/useToast';

export const NETWORK_ERROR_TOAST =
    "couldn't reach temari, check your connection";

/** Returning `false` cancels the event, which stops Inertia rejecting the visit's promise into an unhandled rejection. */
export function installNetworkErrorToast(router: typeof inertiaRouter): void {
    router.on('networkError', (event) => {
        if (event.detail.error.name !== 'HttpNetworkError') {
            return;
        }

        showToast(NETWORK_ERROR_TOAST);

        return false;
    });
}
