import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { WeekSize } from '@/types/inertia';

import WeekSizeLine from './WeekSizeLine';

const weekSize: WeekSize = {
    line: "a steady week, your level hasn't moved.",
    facts: [
        {
            label: 'built on',
            value: '26 km a week',
            note: 'your current level. single weeks land above or below it.',
        },
        {
            label: 'to grow',
            value: '3 steady weeks',
            note: 'run a little more than planned each week.',
        },
    ],
};

describe('WeekSizeLine', () => {
    it('shows only the line until it is tapped', () => {
        render(<WeekSizeLine weekSize={weekSize} />);

        expect(
            screen.getByRole('button', { name: weekSize.line }),
        ).toHaveAttribute('aria-haspopup', 'dialog');
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(screen.queryByText('26 km a week')).not.toBeInTheDocument();
    });

    it('opens every number behind the line, each with its label and note', async () => {
        render(<WeekSizeLine weekSize={weekSize} />);
        fireEvent.click(screen.getByRole('button', { name: weekSize.line }));

        const sheet = screen.getByRole('dialog', { name: 'why this size' });
        for (const fact of weekSize.facts) {
            expect(sheet).toHaveTextContent(
                `${fact.label}${fact.value}${fact.note}`,
            );
        }

        fireEvent.keyDown(sheet, { key: 'Escape' });
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
    });
});
