import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import RecordStaircase, { type RecordStep } from './RecordStaircase';

const STEPS: RecordStep[] = [
    { value_sec: 3600, set_at: '2026-03-01', activity_id: 11, gain_sec: null },
    { value_sec: 3400, set_at: '2026-05-01', activity_id: 12, gain_sec: 200 },
];

describe('RecordStaircase', () => {
    it('opens the run behind every record marker and weekly dot, in date order', () => {
        render(
            <RecordStaircase
                steps={STEPS}
                form={[
                    {
                        week: '2026-04-06',
                        date: '2026-04-06',
                        value_sec: 3550,
                        activity_id: 21,
                    },
                ]}
                goalSec={null}
                kind="distance"
                today="2026-06-01"
            />,
        );

        const links = screen.getAllByRole('link');
        expect(links.map((link) => link.getAttribute('aria-label'))).toEqual([
            'record 1:00:00, 1 mar 2026',
            'week of 6 apr 2026, best 59:10',
            'record 56:40, 1 may 2026',
        ]);
        expect(links.map((link) => link.getAttribute('href'))).toEqual([
            '/activities/11',
            '/activities/21',
            '/activities/12',
        ]);
    });

    it('centres each link on its marker inside the chart padding', () => {
        render(
            <RecordStaircase
                steps={[STEPS[0]!]}
                form={[]}
                goalSec={null}
                kind="distance"
                today="2026-06-01"
            />,
        );

        expect(
            Number.parseFloat(screen.getByRole('link').style.left),
        ).toBeCloseTo((6 / 332) * 100);
    });

    it("places a week's dot on the day its best was run, not on the monday", () => {
        render(
            <RecordStaircase
                steps={[{ ...STEPS[0]!, activity_id: null }]}
                form={[
                    {
                        week: '2026-03-02',
                        date: '2026-03-04',
                        value_sec: 3650,
                        activity_id: 31,
                    },
                ]}
                goalSec={null}
                kind="distance"
                today="2026-03-11"
            />,
        );

        expect(
            Number.parseFloat(screen.getByRole('link').style.left),
        ).toBeCloseTo(((96 + 6) / 332) * 100);
    });

    it('leaves a marker whose run is gone without a link', () => {
        render(
            <RecordStaircase
                steps={[{ ...STEPS[0]!, activity_id: null }]}
                form={[]}
                goalSec={null}
                kind="distance"
                today="2026-06-01"
            />,
        );

        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('labels the goal line in the record unit and spans from the first record to today', () => {
        render(
            <RecordStaircase
                steps={STEPS}
                form={[]}
                goalSec={290}
                kind="pace"
                today="2026-06-01"
            />,
        );

        expect(screen.getByText('goal 4:50')).toBeInTheDocument();
        expect(screen.getByText('1 mar 2026')).toBeInTheDocument();
        expect(screen.getByText('today')).toBeInTheDocument();
    });

    it('draws nothing without a record', () => {
        const { container } = render(
            <RecordStaircase
                steps={[]}
                form={[]}
                goalSec={null}
                kind="distance"
                today="2026-06-01"
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});
