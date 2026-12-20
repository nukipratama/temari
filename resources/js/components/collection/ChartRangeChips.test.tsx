import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import ChartRangeChips from './ChartRangeChips';

const FULL = { start: 0, end: 200 };

function chip(name: string) {
    return screen.getByRole('button', { name });
}

describe('ChartRangeChips', () => {
    it('offers only the ranges shorter than the data, plus all', () => {
        render(
            <ChartRangeChips
                ranges={['1M', '3M', '6M', '1Y']}
                full={FULL}
                window={FULL}
                onChange={vi.fn()}
            />,
        );

        expect(
            screen.getAllByRole('button').map((button) => button.textContent),
        ).toEqual(['1M', '3M', '6M', 'all']);
        expect(chip('all')).toHaveAttribute('aria-pressed', 'true');
    });

    it('renders nothing when no range is shorter than the data', () => {
        const { container } = render(
            <ChartRangeChips
                ranges={['1M']}
                full={{ start: 0, end: 20 }}
                window={{ start: 0, end: 20 }}
                onChange={vi.fn()}
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('presses the range the window ends today with, and none after a free zoom', () => {
        const { rerender } = render(
            <ChartRangeChips
                ranges={['1M', '3M']}
                full={FULL}
                window={{ start: 110, end: 200 }}
                onChange={vi.fn()}
            />,
        );
        expect(chip('3M')).toHaveAttribute('aria-pressed', 'true');

        rerender(
            <ChartRangeChips
                ranges={['1M', '3M']}
                full={FULL}
                window={{ start: 80, end: 170 }}
                onChange={vi.fn()}
            />,
        );
        for (const button of screen.getAllByRole('button')) {
            expect(button).toHaveAttribute('aria-pressed', 'false');
        }
    });

    it('asks for the range ending today, or the full range for all', () => {
        const onChange = vi.fn();
        render(
            <ChartRangeChips
                ranges={['1M']}
                full={FULL}
                window={{ start: 110, end: 200 }}
                onChange={onChange}
                allLabel="1Y"
            />,
        );

        fireEvent.click(chip('1M'));
        expect(onChange).toHaveBeenLastCalledWith({ start: 170, end: 200 });

        fireEvent.click(chip('1Y'));
        expect(onChange).toHaveBeenLastCalledWith(null);
    });
});
