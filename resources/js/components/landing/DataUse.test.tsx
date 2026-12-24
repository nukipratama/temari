import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import DataUse from './DataUse';

describe('DataUse', () => {
    it("prints the server's wording and links to the whole disclaimer", () => {
        render(
            <DataUse
                dataUse={{ headline: 'Your data', points: ['one.', 'two.'] }}
                trainingDisclaimer={{
                    headline: 'x',
                    text: 'rest if it hurts.',
                }}
            />,
        );

        ['one.', 'two.', 'rest if it hurts.'].forEach((text) =>
            expect(screen.getByText(text)).toBeInTheDocument(),
        );
        expect(
            screen.getByRole('link', { name: 'read the whole disclaimer' }),
        ).toHaveAttribute('href', '/training-disclaimer');
    });

    it('leaves out the half the server did not send', () => {
        render(<DataUse dataUse={{ headline: 'x', points: ['one.'] }} />);

        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });
});
