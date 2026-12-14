import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { renderBold } from '@/lib/richText';

import FoldedText, { FoldToggle } from './FoldedText';

const TEXT =
    'Keep it easy today. Thursday is still in the legs. Drop to a walk if HR climbs.';

function renderFolded(text = TEXT, sentences = 1) {
    return render(
        <FoldedText
            text={text}
            sentences={sentences}
            render={renderBold}
            className="narration"
        />,
    );
}

describe('FoldedText', () => {
    it('starts folded after the first sentences, with a collapsed read more', () => {
        const { container } = renderFolded(TEXT, 2);

        expect(container.querySelector('p')?.textContent).toBe(
            'Keep it easy today. Thursday is still in the legs.',
        );
        expect(
            screen.getByRole('button', { name: 'read more' }),
        ).toHaveAttribute('aria-expanded', 'false');
    });

    it('opens in place to the whole text and folds back', () => {
        const { container } = renderFolded();
        const paragraph = container.querySelector('p') as HTMLElement;
        const toggle = screen.getByRole('button', { name: 'read more' });

        expect(toggle).toHaveAttribute('aria-controls', paragraph.id);

        fireEvent.click(toggle);

        expect(paragraph.textContent).toBe(TEXT);
        expect(
            screen.getByRole('button', { name: 'show less' }),
        ).toHaveAttribute('aria-expanded', 'true');

        fireEvent.click(screen.getByRole('button', { name: 'show less' }));

        expect(paragraph.textContent).toBe('Keep it easy today.');
    });

    it('shows text that is already within the fold whole, with no toggle', () => {
        const { container } = renderFolded('Keep it easy today.');

        expect(container.querySelector('p')?.textContent).toBe(
            'Keep it easy today.',
        );
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('renders both states through the caller, so bold lands in each', () => {
        const { container } = renderFolded('**Easy** today. Then rest.');

        expect(container.querySelector('strong')?.textContent).toBe('Easy');

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));

        expect(container.querySelector('strong')?.textContent).toBe('Easy');
    });
});

describe('FoldToggle', () => {
    it('labels itself from its props and reports its state', () => {
        const { rerender } = render(
            <FoldToggle
                expanded={false}
                onClick={() => undefined}
                more="learn more"
                less="less"
                controls="panel"
            />,
        );

        expect(
            screen.getByRole('button', { name: 'learn more' }),
        ).toHaveAttribute('aria-controls', 'panel');

        rerender(
            <FoldToggle
                expanded
                onClick={() => undefined}
                more="learn more"
                less="less"
            />,
        );

        expect(screen.getByRole('button', { name: 'less' })).toHaveAttribute(
            'aria-expanded',
            'true',
        );
    });
});
