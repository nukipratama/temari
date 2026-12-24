import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import MatchFinder from './MatchFinder';

const RULES = [
    'same kind of run',
    'same distance',
    'same sort of day',
    'enough time between',
    'the oldest one left',
];

const standing = (container: HTMLElement) =>
    container.querySelectorAll('[data-run="in"]').length;

const press = (name: string) =>
    fireEvent.click(screen.getByRole('button', { name }));

function allowMotion() {
    vi.spyOn(window, 'matchMedia').mockReturnValue({
        matches: false,
    } as MediaQueryList);
}

describe('MatchFinder', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    it('reads without a tap: which run, every rule and no answer yet', () => {
        const { container } = render(<MatchFinder />);

        expect(
            screen.getByRole('heading', {
                name: "how we match today's 7.0 km easy run",
            }),
        ).toBeInTheDocument();
        RULES.forEach((rule) =>
            expect(screen.getByText(rule)).toBeInTheDocument(),
        );
        expect(standing(container)).toBe(50);
        expect(screen.getByRole('status')).toBeEmptyDOMElement();
    });

    it('says a match shares the weather and the climb', () => {
        render(<MatchFinder />);

        expect(
            screen.getByText('within 3 degrees, similar climb'),
        ).toBeInTheDocument();
    });

    it('drops runs a rule at a time until one is left', () => {
        allowMotion();
        const { container } = render(<MatchFinder />);

        press('find the match');
        const counts = [standing(container)];
        while (screen.queryByRole('button', { name: 'start again' }) === null) {
            press('find the match');
            act(() => {
                vi.advanceTimersByTime(750);
            });
            counts.push(standing(container));
        }

        expect(counts).toEqual([24, 10, 6, 3, 1]);
    });

    it('answers with the pair the page opens on, and no run to visit', () => {
        render(<MatchFinder />);

        press('find the match');

        expect(screen.getByRole('status')).toHaveTextContent(
            'one match. 29 sec/km faster than the same 7.1 km, 141 days ago.',
        );
        expect(
            screen.getByRole('button', {
                name: '29 sec/km faster than the same 7.1 km, 141 days ago',
            }),
        ).toHaveAttribute('aria-expanded', 'true');
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('starts again from all fifty runs', () => {
        const { container } = render(<MatchFinder />);

        press('find the match');
        press('start again');

        expect(standing(container)).toBe(50);
        expect(screen.getByRole('status')).toBeEmptyDOMElement();
    });
});
