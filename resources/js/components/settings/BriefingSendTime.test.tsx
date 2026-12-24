import { fireEvent, render, screen } from '@testing-library/react';
import { type ComponentProps } from 'react';
import { describe, expect, it, vi } from 'vitest';

import BriefingSendTime from './BriefingSendTime';

function renderField(
    props: Partial<ComponentProps<typeof BriefingSendTime>> = {},
) {
    const onChange = vi.fn();
    const { unmount } = render(
        <BriefingSendTime
            minute={null}
            disabled={false}
            problem={null}
            onChange={onChange}
            {...props}
        />,
    );

    return {
        onChange,
        unmount,
        field: screen.getByLabelText('send the morning briefing at'),
    };
}

describe('BriefingSendTime', () => {
    it('hands over a chosen time as minutes', () => {
        const { onChange, field } = renderField();

        fireEvent.change(field, { target: { value: '05:30' } });

        expect(onChange).toHaveBeenCalledExactlyOnceWith(330);
    });

    it('snaps to the quarter hour before, only once the field is left', () => {
        const { onChange, field } = renderField({ minute: 310 });
        expect(field).toHaveValue('05:10');

        fireEvent.blur(field);

        expect(onChange).toHaveBeenCalledExactlyOnceWith(300);
    });

    it('leaves a time already on the quarter hour alone', () => {
        const { onChange, field } = renderField({ minute: 330 });

        fireEvent.blur(field);

        expect(onChange).not.toHaveBeenCalled();
    });

    it('keeps a refused time on screen with the reason', () => {
        const { field } = renderField({
            minute: 22 * 60 + 30,
            problem: 'needs to be before 22:00',
        });

        expect(field).toHaveValue('22:30');
        expect(field).toHaveAttribute('aria-invalid', 'true');
        expect(screen.getByRole('alert')).toHaveTextContent(
            'needs to be before 22:00',
        );
    });

    it('clears back to automatic, and offers that only with a time set', () => {
        const { onChange, unmount } = renderField({ minute: 285 });

        fireEvent.click(screen.getByRole('button', { name: 'clear' }));

        expect(onChange).toHaveBeenCalledExactlyOnceWith(null);

        unmount();
        renderField();
        expect(
            screen.queryByRole('button', { name: 'clear' }),
        ).not.toBeInTheDocument();
    });

    it('takes an emptied field as automatic', () => {
        const { onChange, field } = renderField({ minute: 285 });

        fireEvent.change(field, { target: { value: '' } });

        expect(onChange).toHaveBeenCalledExactlyOnceWith(null);
    });

    it('disables the field and the clear button together', () => {
        const { field } = renderField({ minute: 285, disabled: true });

        expect(field).toBeDisabled();
        expect(screen.getByRole('button', { name: 'clear' })).toBeDisabled();
    });
});
