import { beforeAll } from 'vitest';

export const nudgeDialog = () =>
    import('@/components/temari/TemariNudgeDialog');

export function preloadIslands(...loads: Array<() => Promise<unknown>>) {
    beforeAll(async () => {
        await Promise.all(loads.map((load) => load()));
    });
}
