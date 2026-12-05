import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import SourceCodeLink from './SourceCodeLink';

describe('SourceCodeLink', () => {
    it('links to the source repository in a new tab', () => {
        render(<SourceCodeLink />);

        const link = screen.getByRole('link', { name: /source code/ });
        expect(link).toHaveAttribute(
            'href',
            'https://github.com/nukipratama/temari',
        );
        expect(link).toHaveAttribute('target', '_blank');
        expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    });

    it('says the app is open source under the AGPL', () => {
        render(<SourceCodeLink />);

        expect(
            screen.getByText('temari is open source under the AGPL'),
        ).toBeInTheDocument();
    });
});
