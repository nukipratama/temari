/**
 * What gets a runner past a failed download: another try, a reload because
 * this page can't recover by itself, or a reload because a deploy replaced the
 * files.
 */
export type DownloadFailure = 'retry' | 'reload' | 'updated';

const PROBE_TIMEOUT_MS = 3000;

/**
 * Tells a deploy from a weak connection by asking for the running app entry:
 * its name carries a hash of everything it reaches, so a new build drops it.
 * WebKit never re-requests a shared chunk that failed once, so a retry that
 * fails while the entry is still served can only be fixed by a reload.
 */
export async function diagnoseFailedDownload(
    failures: number,
): Promise<DownloadFailure> {
    const entry = document.querySelector<HTMLScriptElement>(
        'script[type="module"][src*="/build/assets/app-"]',
    );
    if (entry === null) return 'retry';

    try {
        // The unique query keeps a CDN copy of the old build from answering.
        const response = await fetch(`${entry.src}?fresh=${Date.now()}`, {
            method: 'HEAD',
            cache: 'no-store',
            signal: AbortSignal.timeout(PROBE_TIMEOUT_MS),
        });
        if (response.status === 404) return 'updated';

        return response.ok && failures > 1 ? 'reload' : 'retry';
    } catch {
        return 'retry';
    }
}
