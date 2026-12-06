import { render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { TEN_K_PACING } from '@/components/catalogue/fixtures';

import PacingSplitStrip from './PacingSplitStrip';

describe('PacingSplitStrip', () => {
    it('draws one cell per km with its target pace, the fastest km tallest', () => {
        render(<PacingSplitStrip splits={TEN_K_PACING['-6'] ?? []} />);

        const cells = within(
            screen.getByRole('list', { name: 'target pace per km' }),
        ).getAllByRole('listitem');
        expect(cells).toHaveLength(10);
        expect(cells[0]).toHaveAccessibleName('km 1, 6:16/km');
        expect(cells[9]).toHaveAccessibleName('km 10, 5:56/km');

        const heights = cells.map(
            (cell) =>
                (cell.querySelector('[style]') as HTMLElement).style.height,
        );
        expect(parseFloat(heights[9] ?? '')).toBeGreaterThan(
            parseFloat(heights[0] ?? ''),
        );
    });

    it('labels an odd-length last km by the distance run', () => {
        render(
            <PacingSplitStrip
                splits={[
                    {
                        km: 1,
                        distance_m: 1000,
                        time_sec: 340,
                        pace_sec_per_km: 340,
                        pace_range: {
                            fast_sec_per_km: 333,
                            slow_sec_per_km: 347,
                        },
                    },
                    {
                        km: 2,
                        distance_m: 97,
                        time_sec: 33,
                        pace_sec_per_km: 340,
                        pace_range: {
                            fast_sec_per_km: 333,
                            slow_sec_per_km: 347,
                        },
                    },
                ]}
            />,
        );

        expect(
            screen.getByRole('listitem', { name: 'km 1.1, 5:40/km' }),
        ).toBeInTheDocument();
    });
});
