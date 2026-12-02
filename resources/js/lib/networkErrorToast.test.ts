import type { router as inertiaRouter } from '@inertiajs/react';

import { HttpNetworkError } from '@inertiajs/core';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { showToast } from '@/hooks/useToast';

import {
    installNetworkErrorToast,
    NETWORK_ERROR_TOAST,
} from './networkErrorToast';

vi.mock('@inertiajs/core', () => ({
    HttpNetworkError: class HttpNetworkError extends Error {},
}));
vi.mock('@/hooks/useToast', () => ({ showToast: vi.fn() }));

type Listener = (event: { detail: { error: Error } }) => unknown;

function installedListener(): Listener {
    let listener: Listener | undefined;
    const on = vi.fn((type: string, callback: Listener) => {
        if (type === 'networkError') {
            listener = callback;
        }
    });
    installNetworkErrorToast({ on } as unknown as typeof inertiaRouter);

    if (listener === undefined) {
        throw new Error('networkError listener was not registered');
    }

    return listener;
}

describe('installNetworkErrorToast', () => {
    beforeEach(() => {
        vi.mocked(showToast).mockClear();
    });

    it('toasts and cancels a visit that never reached the server', () => {
        const listener = installedListener();

        expect(
            listener({
                detail: { error: new HttpNetworkError('Network error') },
            }),
        ).toBe(false);
        expect(showToast).toHaveBeenCalledWith(NETWORK_ERROR_TOAST);
    });

    it('leaves an error thrown while handling the response to reject', () => {
        const listener = installedListener();

        expect(
            listener({
                detail: { error: new Error('Inertia page not found: Missing') },
            }),
        ).toBeUndefined();
        expect(showToast).not.toHaveBeenCalled();
    });
});
