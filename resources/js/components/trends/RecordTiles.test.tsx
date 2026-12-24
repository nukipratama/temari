import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import RecordTiles from './RecordTiles';

describe('RecordTiles', () => {
    it('opens each set record, says what sets the others, and links to all of them', () => {
        render(
            <RecordTiles
                records={[
                    { category: '5km', value_sec: 1716, set_at: '2026-09-20' },
                    { category: 'marathon', value_sec: null, set_at: null },
                ]}
            />,
        );

        expect(
            screen.getByRole('link', { name: /5 km\s*28:36\s*20 sep 2026/ }),
        ).toHaveAttribute('href', '/records/5km');
        expect(screen.getByText('not yet')).toBeInTheDocument();
        expect(screen.getByText('run 42.2 km')).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: /marathon/ }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'all 11 records' }),
        ).toHaveAttribute('href', '/records');
    });
});
