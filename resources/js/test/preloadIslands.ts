import { beforeAll } from 'vitest';

export const nudgeDialog = () =>
    import('@/components/temari/TemariNudgeDialog');

/** Imports the pieces a tap opens before the file's tests, so the runner's cold import isn't counted against an open's wait. */
export function preloadIslands(...loads: Array<() => Promise<unknown>>) {
    beforeAll(async () => {
        await Promise.all(loads.map((load) => load()));
    });
}
