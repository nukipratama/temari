import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import RecordsIndex, { type RecordRow } from './Index';

function row(
    overrides: Partial<RecordRow> & Pick<RecordRow, 'category'>,
): RecordRow {
    return { value_sec: null, set_at: null, activity_id: null, ...overrides };
}

describe('Records/Index', () => {
    it('lists each group, with every best opening its record and the ones not yet set saying what sets them', () => {
        render(
            <RecordsIndex
                groups={[
                    {
                        key: 'distances',
                        records: [
                            row({
                                category: '5km',
                                value_sec: 1712,
                                set_at: '2026-04-01T07:00:00',
                            }),
                            row({ category: 'marathon' }),
                        ],
                    },
                    {
                        key: 'pace',
                        records: [
                            row({
                                category: 'best_20min',
                                value_sec: 301,
                                set_at: '2026-05-02',
                            }),
                        ],
                    },
                ]}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'distances' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('heading', { name: 'best pace held' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: /5 km\s*1 apr 2026\s*28:32/ }),
        ).toHaveAttribute('href', '/records/5km');
        expect(
            screen.getByRole('link', {
                name: /20 min\s*2 may 2026\s*5:01\s*\/km/,
            }),
        ).toHaveAttribute('href', '/records/best_20min');
        expect(screen.getByText('not yet')).toBeInTheDocument();
        expect(screen.getByText('run 42.2 km')).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: /marathon/ }),
        ).not.toBeInTheDocument();
    });
});
