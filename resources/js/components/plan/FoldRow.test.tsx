import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import FoldRow from './FoldRow';

describe('FoldRow', () => {
    it('says what is behind it, then opens and closes it in place', () => {
        render(
            <FoldRow title="Season weeks" detail="12 weeks" aside="32 km next">
                <p>every week</p>
            </FoldRow>,
        );

        const row = screen.getByRole('button', {
            name: /^Season weeks.*32 km next$/,
        });
        expect(row).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByText('every week')).not.toBeInTheDocument();

        fireEvent.click(row);
        expect(row).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByText('every week').parentElement).toHaveAttribute(
            'id',
            row.getAttribute('aria-controls'),
        );

        fireEvent.click(row);
        expect(screen.queryByText('every week')).not.toBeInTheDocument();
    });
});
