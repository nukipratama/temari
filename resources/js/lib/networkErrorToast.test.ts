import type { router as inertiaRouter } from '@inertiajs/react';

import { beforeEach, describe, expect, it, vi } from 'vitest';

import { showToast } from '@/hooks/useToast';

import {
    installNetworkErrorToast,
    NETWORK_ERROR_TOAST,
} from './networkErrorToast';

vi.mock('@/hooks/useToast', () => ({ showToast: vi.fn() }));

describe('installNetworkErrorToast', () => {
    beforeEach(() => {
        vi.mocked(showToast).mockClear();
    });

    it('toasts and cancels a visit that never reached the server', () => {
        let listener: (() => unknown) | undefined;
        const on = vi.fn((type: string, callback: () => unknown) => {
            if (type === 'networkError') {
                listener = callback;
            }
        });
        installNetworkErrorToast({ on } as unknown as typeof inertiaRouter);

        expect(listener?.()).toBe(false);
        expect(showToast).toHaveBeenCalledWith(NETWORK_ERROR_TOAST);
    });
});
