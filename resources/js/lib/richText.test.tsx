import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { leadingSentences, renderBold, stripEdgeQuotes } from './richText';

describe('stripEdgeQuotes', () => {
    it('leaves text without a leading quote untouched', () => {
        expect(stripEdgeQuotes('Zone Two Zen rarely happens')).toBe(
            'Zone Two Zen rarely happens',
        );
    });

    it('unwraps a leading quoted name so it does not double the decorative frame', () => {
        expect(stripEdgeQuotes('"Zone Two Zen" rarely happens')).toBe(
            'Zone Two Zen rarely happens',
        );
    });

    it('unwraps a whole-line straight-quoted string', () => {
        expect(stripEdgeQuotes('"your run was steady"')).toBe(
            'your run was steady',
        );
    });

    it('handles a leading curly quote', () => {
        expect(stripEdgeQuotes('“Zone Two Zen” rarely')).toBe(
            'Zone Two Zen rarely',
        );
    });

    it('drops a lone leading quote with no matching close', () => {
        expect(stripEdgeQuotes('"kept running without stopping')).toBe(
            'kept running without stopping',
        );
    });

    it('leaves a mid-string pace quote (5\'30") untouched', () => {
        expect(stripEdgeQuotes('pace 5\'30" is great')).toBe(
            'pace 5\'30" is great',
        );
    });
});

describe('leadingSentences', () => {
    const text = 'Keep it easy. Thursday is in the legs.\n\nHold your pace.';

    it('returns the first sentence', () => {
        expect(leadingSentences(text, 1)).toBe('Keep it easy.');
    });

    it('returns the first two sentences across a paragraph break', () => {
        expect(leadingSentences(text, 2)).toBe(
            'Keep it easy. Thursday is in the legs.',
        );
    });

    it('returns all of the text when it has no more sentences than asked for', () => {
        expect(leadingSentences(text, 3)).toBe(text);
        expect(leadingSentences('Keep it easy.', 1)).toBe('Keep it easy.');
    });

    it('keeps a decimal inside its sentence', () => {
        expect(leadingSentences('You ran 25.5 km. Easy now.', 1)).toBe(
            'You ran 25.5 km.',
        );
    });

    it('ends a sentence on a stop followed by a closing quote or bracket', () => {
        expect(leadingSentences('He said "go." Then he went.', 1)).toBe(
            'He said "go."',
        );
    });

    it('never ends a sentence inside a bold or cited span', () => {
        expect(leadingSentences('So **go easy. Really.** Then rest.', 1)).toBe(
            'So **go easy. Really.** Then rest.',
        );
        expect(
            leadingSentences(
                'Keep to [an easy run. Short.](session:today). Rest.',
                1,
            ),
        ).toBe('Keep to [an easy run. Short.](session:today).');
    });
});

describe('renderBold', () => {
    it('returns plain text unchanged when there is no bold', () => {
        render(<div>{renderBold('hello world')}</div>);
        expect(screen.getByText('hello world')).toBeInTheDocument();
    });

    it('wraps **bold** spans in a font-bold <strong>', () => {
        const { container } = render(
            <div>{renderBold('your run was **steady** today')}</div>,
        );
        const strong = container.querySelector('strong');
        expect(strong).not.toBeNull();
        expect(strong).toHaveTextContent('steady');
        expect(strong).toHaveClass('font-bold');
    });

    it('handles multiple bold spans', () => {
        const { container } = render(
            <div>{renderBold('**a** and **b**')}</div>,
        );
        expect(container.querySelectorAll('strong')).toHaveLength(2);
    });

    it('leaves dangling asterisks untouched', () => {
        render(<div>{renderBold('price **cheap')}</div>);
        expect(screen.getByText('price **cheap')).toBeInTheDocument();
    });

    it('turns a blank line into a short paragraph gap instead of an empty line', () => {
        const { container } = render(
            <p>
                {renderBold('first **para**.\n\n\nsecond para.\nsame para.')}
            </p>,
        );
        const gaps = container.querySelectorAll('[data-paragraph-gap]');
        expect(gaps).toHaveLength(1);
        expect(gaps[0]).toHaveClass('block', 'h-[0.6em]');
        expect(container.textContent).toBe(
            'first para.second para.\nsame para.',
        );
    });
});
