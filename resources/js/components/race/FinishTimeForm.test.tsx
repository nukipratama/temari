import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import FinishTimeForm from './FinishTimeForm';

describe('FinishTimeForm', () => {
    it('saves the typed time in seconds, once it is long enough to be a finish', () => {
        const onSave = vi.fn();
        render(<FinishTimeForm processing={false} onSave={onSave} />);

        const save = screen.getByRole('button', { name: 'save time' });
        expect(save).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Finish minutes'), {
            target: { value: '51' },
        });
        fireEvent.change(screen.getByLabelText('Finish seconds'), {
            target: { value: '30' },
        });
        fireEvent.click(save);

        expect(onSave).toHaveBeenCalledExactlyOnceWith(3_090);
    });

    it('keeps an emptied field empty while typing and counts it as 0', () => {
        render(<FinishTimeForm processing={false} onSave={vi.fn()} />);
        const minutes =
            screen.getByLabelText<HTMLInputElement>('Finish minutes');
        fireEvent.change(minutes, { target: { value: '51' } });

        fireEvent.change(minutes, { target: { value: '' } });
        expect(minutes.value).toBe('');
        expect(
            screen.getByRole('button', { name: 'save time' }),
        ).toBeDisabled();

        fireEvent.blur(minutes);
        expect(minutes.value).toBe('0');
    });

    it('cannot be sent twice while the first save is on its way', () => {
        render(<FinishTimeForm processing onSave={vi.fn()} />);
        fireEvent.change(screen.getByLabelText('Finish minutes'), {
            target: { value: '51' },
        });

        expect(
            screen.getByRole('button', { name: 'save time' }),
        ).toBeDisabled();
    });

    it('lets the fields and the button wrap instead of running past a narrow card', () => {
        render(<FinishTimeForm processing={false} onSave={vi.fn()} />);

        expect(
            screen.getByRole('button', { name: 'save time' }).parentElement,
        ).toHaveClass('flex-wrap');
    });
});
