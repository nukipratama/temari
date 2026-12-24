import { describe, expect, it } from 'vitest';

import { weeklySnapshot } from '@/components/catalogue/fixtures';
import { defined } from '@/test/defined';

import { run } from './runFixture';
import {
    groupByWeek,
    runsLabel,
    weekTotals,
    type RunWithDetail,
} from './weekBuckets';

describe('groupByWeek', () => {
    it('buckets runs by ISO week, Monday-start', () => {
        const buckets = groupByWeek([
            run(101, 'Tuesday', '2026-05-19T06:00:00'),
            run(102, 'Sunday', '2026-05-24T06:00:00'),
            run(103, 'Last week', '2026-05-12T06:00:00'),
        ]);

        expect(buckets.map((b) => b.weekStart)).toEqual([
            '2026-05-18',
            '2026-05-11',
        ]);
        expect(defined(buckets[0]).weekEnding).toBe('2026-05-24');
        expect(defined(buckets[0]).runs.length).toBe(2);
        expect(defined(buckets[0]).totalKm).toBeCloseTo(10);
    });

    it('collects dateless runs into one bucket at the end', () => {
        const buckets = groupByWeek([
            run(101, 'Tuesday', '2026-05-19T06:00:00'),
            run(999, 'No date', null),
        ]);

        expect(buckets[buckets.length - 1]).toMatchObject({
            weekStart: 'orphans',
            weekEnding: 'orphans',
            label: 'no date',
            totalKm: 5,
        });
    });

    it('skips a row with no detail rather than throwing', () => {
        const headless = {
            id: 1,
            user_id: 1,
            analyzed_at: null,
            detail: null,
        } as unknown as RunWithDetail;

        expect(groupByWeek([headless])).toEqual([]);
    });

    it('counts a run with no distance as a run of zero km', () => {
        const bare = run(101, 'No metrics', '2026-05-19T06:00:00');
        bare.detail.distance = null;

        const bucket = defined(groupByWeek([bare])[0]);

        expect(bucket.runs).toHaveLength(1);
        expect(bucket.totalKm).toBe(0);
    });
});

describe('weekTotals', () => {
    const bucket = defined(
        groupByWeek([run(101, 'Tuesday', '2026-05-19T06:00:00')])[0],
    );

    it.each([
        ['no snapshot', null, { runs: 1, km: 5 }],
        [
            'the running week, whose snapshot may be stale',
            weeklySnapshot({ is_current_week: true, runs: 9, distance_km: 90 }),
            { runs: 1, km: 5 },
        ],
        [
            'a closed week',
            weeklySnapshot({
                is_current_week: false,
                runs: 4,
                distance_km: 35.5,
            }),
            { runs: 4, km: 35.5 },
        ],
        [
            'a closed week with an empty snapshot',
            weeklySnapshot({
                is_current_week: false,
                runs: null,
                distance_km: null,
            }),
            { runs: 1, km: 5 },
        ],
    ])('totals %s', (_, snapshot, totals) => {
        expect(weekTotals(bucket, snapshot)).toEqual(totals);
    });
});

describe('runsLabel', () => {
    it('counts one run without an s', () => {
        expect([0, 1, 2].map(runsLabel)).toEqual(['0 runs', '1 run', '2 runs']);
    });
});
