import { fireEvent, render, screen } from '@testing-library/react';
import { Bell } from 'lucide-react';
import { describe, expect, it } from 'vitest';

import SettingsGroupRow from './SettingsGroupRow';

function row(props: { unsaved?: boolean; defaultOpen?: boolean } = {}) {
    return (
        <SettingsGroupRow
            icon={Bell}
            title="notifications"
            detail="on"
            {...props}
        >
            <input aria-label="inside" />
        </SettingsGroupRow>
    );
}

const trigger = () => screen.getByRole('button', { name: /notifications/ });

describe('SettingsGroupRow', () => {
    it('states what is saved and stays closed until tapped', () => {
        render(row());

        expect(trigger()).toHaveAttribute('aria-expanded', 'false');
        expect(trigger()).toHaveTextContent('on');
        expect(screen.queryByLabelText('inside')).not.toBeInTheDocument();

        fireEvent.click(trigger());
        expect(trigger()).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByLabelText('inside')).toBeVisible();
    });

    it('keeps what was typed inside when it is closed and opened again', () => {
        render(row());
        fireEvent.click(trigger());
        fireEvent.change(screen.getByLabelText('inside'), {
            target: { value: 'typed' },
        });

        fireEvent.click(trigger());
        fireEvent.click(trigger());

        expect(screen.getByLabelText('inside')).toHaveValue('typed');
    });

    it('says when it holds a change that is not saved', () => {
        const { rerender } = render(row());
        expect(screen.queryByText('not saved yet')).not.toBeInTheDocument();

        rerender(row({ unsaved: true }));
        expect(screen.getByText('not saved yet')).toBeInTheDocument();
    });

    it('can start open', () => {
        render(row({ defaultOpen: true }));

        expect(screen.getByLabelText('inside')).toBeVisible();
    });
});
