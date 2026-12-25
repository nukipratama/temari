import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PageTitle from './PageTitle';

describe('PageTitle', () => {
    it("is the page's one h1, marked to sit in the top bar's row", () => {
        render(<PageTitle>settings</PageTitle>);

        expect(
            screen.getByRole('heading', { level: 1, name: 'settings' }),
        ).toHaveClass('page-title');
    });
});
