import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import RecordsCard from './RecordsCard';

describe('RecordsCard', () => {
    it('shows each best with the date it was set, every tile opening its record', () => {
        render(
            <RecordsCard
                records={[
                    {
                        category: 'half_marathon',
                        value_sec: 6305,
                        set_at: '2026-11-18',
                    },
                    { category: 'marathon', value_sec: null, set_at: null },
                ]}
            />,
        );

        expect(
            screen.getByRole('link', { name: /half\s*1:45:05\s*18 nov 2026/ }),
        ).toHaveAttribute('href', '/records/half_marathon');
        expect(
            screen.getByRole('link', {
                name: /marathon\s*not yet\s*run 42\.2 km/,
            }),
        ).toHaveAttribute('href', '/records/marathon');
        expect(screen.getByRole('link', { name: 'see all' })).toHaveAttribute(
            'href',
            '/records',
        );
    });
});
