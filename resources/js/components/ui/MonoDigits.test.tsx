import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import MonoDigits from './MonoDigits';

function monoRuns(container: HTMLElement): string[] {
    return Array.from(container.querySelectorAll('.font-mono')).map(
        (el) => el.textContent ?? '',
    );
}

describe('MonoDigits', () => {
    it('sets each digit run in mono and leaves the words sans', () => {
        const { container } = render(
            <p>
                <MonoDigits>Season · week 4 of 13</MonoDigits>
            </p>,
        );

        expect(monoRuns(container)).toEqual(['4', '13']);
        expect(container.textContent).toBe('Season · week 4 of 13');
    });

    it('keeps a zone letter with its digit', () => {
        const { container } = render(
            <p>
                <MonoDigits>Z2 · easy 100%</MonoDigits>
            </p>,
        );

        expect(monoRuns(container)).toEqual(['Z2', '100']);
    });

    it('keeps decimals and clock times in one run', () => {
        const { container } = render(
            <p>
                <MonoDigits>5.5 km at 4:30</MonoDigits>
            </p>,
        );

        expect(monoRuns(container)).toEqual(['5.5', '4:30']);
    });

    it('wraps a numeric child and passes elements through untouched', () => {
        const { container } = render(
            <p>
                <MonoDigits>
                    lap {3} <em>of 8</em>
                </MonoDigits>
            </p>,
        );

        expect(monoRuns(container)).toEqual(['3']);
        expect(container.querySelector('em')?.textContent).toBe('of 8');
    });

    it('adds no markup when there are no digits', () => {
        const { container } = render(
            <p>
                <MonoDigits>pacing plan</MonoDigits>
            </p>,
        );

        expect(container.querySelector('.font-mono')).toBeNull();
        expect(container.textContent).toBe('pacing plan');
    });

    it('carries tabular-nums on every wrapped run', () => {
        const { container } = render(
            <p>
                <MonoDigits>week 4</MonoDigits>
            </p>,
        );

        expect(container.querySelector('.font-mono')).toHaveClass(
            'tabular-nums',
        );
    });
});
