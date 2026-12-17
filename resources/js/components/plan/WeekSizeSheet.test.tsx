import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { WeekSize } from '@/types/inertia';

import WeekSizeSheet from './WeekSizeSheet';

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

describe('WeekSizeSheet', () => {
    it('repeats the line above every number, each with its label and note', () => {
        render(
            <WeekSizeSheet weekSize={weekSize} open onOpenChange={vi.fn()} />,
        );

        const sheet = screen.getByRole('dialog', { name: 'why this size' });
        expect(sheet).toHaveTextContent(weekSize.line);
        for (const fact of weekSize.facts) {
            expect(sheet).toHaveTextContent(
                `${fact.label}${fact.value}${fact.note}`,
            );
        }
    });

    it('draws nothing while closed', () => {
        render(
            <WeekSizeSheet
                weekSize={weekSize}
                open={false}
                onOpenChange={vi.fn()}
            />,
        );

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
});
