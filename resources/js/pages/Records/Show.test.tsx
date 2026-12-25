import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { setMockDeferred } from '@/test/setup';

import RecordsShow from './Show';

const STEPS = [
    { value_sec: 3600, set_at: '2026-03-01', activity_id: 11, gain_sec: null },
    { value_sec: 3330, set_at: '2026-05-01', activity_id: null, gain_sec: 270 },
];

describe('Records/Show', () => {
    it('leads with the record, when it was set and its gain, then every record run newest first', () => {
        render(
            <RecordsShow
                category="10km"
                steps={STEPS}
                goal_sec={null}
                form={[]}
            />,
        );

        expect(
            screen.getByRole('heading', { level: 1, name: '10 km record' }),
        ).toBeInTheDocument();
        expect(screen.getAllByText('55:30')).toHaveLength(2);
        expect(screen.getByText(/set 1 may 2026/)).toHaveTextContent(
            'set 1 may 2026 · 4:30 faster than the one before',
        );
        const rows = screen.getAllByRole('listitem');
        expect(rows[0]).toHaveTextContent('1 may 2026−4:3055:30');
        expect(rows[1]).toHaveTextContent('1 mar 2026first1:00:00');
        expect(
            screen.getByRole('link', { name: /1 mar 2026first/ }),
        ).toHaveAttribute('href', '/activities/11');
    });

    it('reads a pace window in pace, its gain per km', () => {
        render(
            <RecordsShow
                category="best_20min"
                steps={[
                    {
                        value_sec: 310,
                        set_at: '2026-03-01',
                        activity_id: 1,
                        gain_sec: null,
                    },
                    {
                        value_sec: 302,
                        set_at: '2026-04-01',
                        activity_id: 2,
                        gain_sec: 8,
                    },
                ]}
                goal_sec={null}
                form={[]}
            />,
        );

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'best pace, 20 min',
            }),
        ).toBeInTheDocument();
        expect(screen.getByText(/set 1 apr 2026/)).toHaveTextContent(
            '0:08/km faster than the one before',
        );
    });

    it('holds the chart on a skeleton until the recent form arrives', () => {
        setMockDeferred(['form']);

        const { container } = render(
            <RecordsShow category="10km" steps={STEPS} goal_sec={null} />,
        );

        expect(container.querySelector('.skeleton')).not.toBeNull();
        expect(screen.queryByRole('figure')).not.toBeInTheDocument();
    });

    it('says what sets a record the athlete has not set yet', () => {
        render(
            <RecordsShow
                category="marathon"
                steps={[]}
                goal_sec={null}
                form={[]}
            />,
        );

        expect(screen.getByText('not yet')).toBeInTheDocument();
        expect(screen.getByText('run 42.2 km to set it.')).toBeInTheDocument();
        expect(screen.queryByText('how it came down')).not.toBeInTheDocument();
    });
});
