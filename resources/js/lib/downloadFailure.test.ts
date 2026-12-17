import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { diagnoseFailedDownload } from './downloadFailure';

const probe = vi.fn<typeof fetch>();

beforeEach(() => {
    vi.stubGlobal('fetch', probe);
    const entry = document.createElement('script');
    entry.type = 'module';
    entry.setAttribute('src', '/build/assets/app-abc123.js');
    document.head.append(entry);
});

afterEach(() => {
    probe.mockReset();
    vi.unstubAllGlobals();
    document.head
        .querySelectorAll('script[type="module"]')
        .forEach((script) => script.remove());
});

describe('diagnoseFailedDownload', () => {
    it('reads a missing app entry as a deploy that replaced the files', async () => {
        probe.mockResolvedValue(new Response(null, { status: 404 }));

        expect(await diagnoseFailedDownload(1)).toBe('updated');
    });

    it('asks past every cache, so an edge copy of the old build cannot answer', async () => {
        probe.mockResolvedValue(new Response(null, { status: 200 }));

        await diagnoseFailedDownload(1);

        const [url, options] = probe.mock.calls[0] ?? [];
        expect(url).toMatch(/\/build\/assets\/app-abc123\.js\?fresh=\d+$/);
        expect(options).toMatchObject({ method: 'HEAD', cache: 'no-store' });
    });

    it('asks for another try when temari cannot be reached', async () => {
        probe.mockRejectedValue(new TypeError('Failed to fetch'));

        expect(await diagnoseFailedDownload(1)).toBe('retry');
        expect(await diagnoseFailedDownload(2)).toBe('retry');
    });

    it('asks for another try while a deploy is still rolling', async () => {
        probe.mockResolvedValue(new Response(null, { status: 502 }));

        expect(await diagnoseFailedDownload(2)).toBe('retry');
    });

    it('asks for a reload once a retry fails with temari in reach', async () => {
        probe.mockResolvedValue(new Response(null, { status: 200 }));

        expect(await diagnoseFailedDownload(1)).toBe('retry');
        expect(await diagnoseFailedDownload(2)).toBe('reload');
    });

    it('asks for another try when the page has no built entry', async () => {
        document.head.querySelector('script[type="module"]')?.remove();

        expect(await diagnoseFailedDownload(1)).toBe('retry');
        expect(probe).not.toHaveBeenCalled();
    });
});
