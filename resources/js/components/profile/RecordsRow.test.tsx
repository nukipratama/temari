import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import RecordsRow from './RecordsRow';

describe('RecordsRow', () => {
    it('names the newest record and opens all of them', () => {
        render(
            <RecordsRow
                records={[
                    { category: '5km', value_sec: 1_716, set_at: '2026-09-20' },
                    {
                        category: '10km',
                        value_sec: 3_480,
                        set_at: '2026-12-20',
                    },
                    { category: 'marathon', value_sec: null, set_at: null },
                ]}
            />,
        );

        const link = screen.getByRole('link', { name: /records/ });
        expect(link).toHaveAttribute('href', '/records');
        expect(link).toHaveTextContent('latest: 10 km in 58:00 on dec 20');
    });

    it('draws nothing before the first record', () => {
        const { container } = render(
            <RecordsRow
                records={[
                    { category: 'marathon', value_sec: null, set_at: null },
                ]}
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});
