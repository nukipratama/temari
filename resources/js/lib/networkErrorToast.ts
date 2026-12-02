import type { router as inertiaRouter } from '@inertiajs/react';

import { HttpNetworkError } from '@inertiajs/core';

import { showToast } from '@/hooks/useToast';

export const NETWORK_ERROR_TOAST =
    "couldn't reach temari, check your connection";

/** Returning `false` cancels the event, which stops Inertia rejecting the visit's promise into an unhandled rejection. */
export function installNetworkErrorToast(router: typeof inertiaRouter): void {
    router.on('networkError', (event) => {
        if (!(event.detail.error instanceof HttpNetworkError)) {
            return;
        }

        showToast(NETWORK_ERROR_TOAST);

        return false;
    });
}
