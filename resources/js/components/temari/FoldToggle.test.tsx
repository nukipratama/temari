import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import FoldToggle from './FoldToggle';

describe('FoldToggle', () => {
    it('reads read more while folded and show less once expanded', () => {
        const { rerender } = render(
            <FoldToggle expanded={false} onClick={() => undefined} />,
        );

        expect(
            screen.getByRole('button', { name: 'read more' }),
        ).toHaveAttribute('aria-expanded', 'false');

        rerender(<FoldToggle expanded onClick={() => undefined} />);

        expect(
            screen.getByRole('button', { name: 'show less' }),
        ).toHaveAttribute('aria-expanded', 'true');
    });

    it('takes its labels and the id it controls from its props', () => {
        render(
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
    });

    it('calls back on click', () => {
        const onClick = vi.fn();
        render(<FoldToggle expanded={false} onClick={onClick} />);

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));

        expect(onClick).toHaveBeenCalledOnce();
    });
});
