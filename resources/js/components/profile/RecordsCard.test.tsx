import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import RecordsCard from './RecordsCard';

describe('RecordsCard', () => {
    it('shows each best with the date it was set, opening its record, and says what sets one not yet set', () => {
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
        expect(screen.getByText('not yet')).toBeInTheDocument();
        expect(screen.getByText('run 42.2 km')).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: /^marathon/ }),
        ).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'see all' })).toHaveAttribute(
            'href',
            '/records',
        );
    });
});
