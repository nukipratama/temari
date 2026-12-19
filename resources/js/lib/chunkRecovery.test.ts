import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { downloadPage, recoverFromStaleChunks } from './chunkRecovery';

const reload = vi.fn(() => true);
let uninstall: () => void;
let finishPage: () => Promise<void>;

function preloadError(): Event {
    const event = new Event('vite:preloadError', { cancelable: true });
    window.dispatchEvent(event);
    return event;
}

/** A fresh page load: the listener re-registers, sessionStorage survives. */
function boot(): void {
    uninstall?.();
    uninstall = recoverFromStaleChunks(reload);
}

beforeEach(() => {
    vi.useFakeTimers();
    sessionStorage.clear();
    boot();
    let arrive = (): void => undefined;
    const download = downloadPage(
        () =>
            new Promise<void>((resolve) => {
                arrive = resolve;
            }),
    );
    finishPage = () => {
        arrive();
        return download;
    };
});

afterEach(async () => {
    await finishPage();
    uninstall();
    vi.useRealTimers();
    reload.mockClear();
});

describe('recoverFromStaleChunks', () => {
    it('reloads in full when a chunk fails to load', () => {
        const event = preloadError();

        expect(reload).toHaveBeenCalledOnce();
        expect(event.defaultPrevented).toBe(true);
    });

    it('swallows the rest of the same failed batch while the reload is under way', () => {
        preloadError();

        const followUp = preloadError();

        expect(reload).toHaveBeenCalledOnce();
        expect(followUp.defaultPrevented).toBe(true);
    });

    it('lets a failure right after the reload surface instead of looping', () => {
        preloadError();
        reload.mockClear();
        boot();

        vi.advanceTimersByTime(2_000);
        const event = preloadError();

        expect(reload).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('recovers again after a later deploy in the same session', () => {
        preloadError();
        reload.mockClear();
        boot();

        vi.advanceTimersByTime(60_000);
        preloadError();

        expect(reload).toHaveBeenCalledOnce();
    });
});

describe('recoverFromStaleChunks outside a page download', () => {
    it('leaves the error to its importer when no visit is in flight', () => {
        reload.mockReturnValueOnce(false);

        const event = preloadError();
        const next = preloadError();

        expect(event.defaultPrevented).toBe(false);
        expect(reload).toHaveBeenCalledTimes(2);
        expect(next.defaultPrevented).toBe(true);
    });

    it('leaves a sheet or chart that fails during a visit to say so itself', async () => {
        await finishPage();

        const event = preloadError();

        expect(reload).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('stops counting a page whose download failed', async () => {
        await finishPage();
        await expect(
            downloadPage(() => Promise.reject(new Error('offline'))),
        ).rejects.toThrow('offline');

        preloadError();

        expect(reload).not.toHaveBeenCalled();
    });
});
