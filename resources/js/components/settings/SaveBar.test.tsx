import { fireEvent, render, screen } from '@testing-library/react';
import { type ComponentProps } from 'react';
import { describe, expect, it, vi } from 'vitest';

import SaveBar from './SaveBar';

function renderBar(props: Partial<ComponentProps<typeof SaveBar>> = {}) {
    const handlers = { onUndo: vi.fn(), onSave: vi.fn() };
    render(
        <SaveBar
            count={1}
            problem={null}
            rebuildsPlan={false}
            state={{ phase: 'editing' }}
            {...handlers}
            {...props}
        />,
    );

    return handlers;
}

describe('SaveBar', () => {
    it('draws nothing while there is nothing to save', () => {
        renderBar({ count: 0 });

        expect(
            screen.queryByRole('region', { name: 'unsaved changes' }),
        ).not.toBeInTheDocument();
    });

    it('counts the changes and offers undo and save', () => {
        const { onUndo, onSave } = renderBar({ count: 2 });

        expect(screen.getByRole('status')).toHaveTextContent(/^2 changes$/);

        fireEvent.click(screen.getByRole('button', { name: 'undo' }));
        fireEvent.click(screen.getByRole('button', { name: 'save' }));
        expect(onUndo).toHaveBeenCalledOnce();
        expect(onSave).toHaveBeenCalledOnce();
    });

    it('says when the changes rebuild the plan', () => {
        renderBar({ rebuildsPlan: true });

        expect(screen.getByRole('status')).toHaveTextContent('1 change');
        expect(screen.getByText('rebuilds your plan')).toBeInTheDocument();
    });

    it('shuts save and gives the reason while something is wrong', () => {
        renderBar({
            rebuildsPlan: true,
            problem: 'pick 1 more day to match 4x a week',
        });

        expect(screen.getByRole('button', { name: 'save' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'undo' })).toBeEnabled();
        expect(
            screen.getByText('pick 1 more day to match 4x a week'),
        ).toHaveClass('text-ember-ink');
        expect(
            screen.queryByText('rebuilds your plan'),
        ).not.toBeInTheDocument();
    });

    it.each([
        ['is glass while all is well', {}, true],
        [
            'turns solid while a save is blocked',
            { problem: 'pick 1 more day' },
            false,
        ],
        [
            'turns solid after a failed save',
            { state: { phase: 'failed' } as const },
            false,
        ],
    ])('%s', (_, props, glass) => {
        renderBar(props);

        const bar = screen.getByRole('region', {
            name: 'unsaved changes',
        }).firstElementChild!;
        expect(bar.classList.contains('glass')).toBe(glass);
        expect(bar.classList.contains('bg-popover')).toBe(!glass);
    });

    it('takes no second tap while saving', () => {
        renderBar({ state: { phase: 'saving', plan: true } });

        expect(screen.getByRole('status')).toHaveTextContent('saving…');
        expect(screen.getByText('rebuilding your plan')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'save' })).toBeDisabled();
        expect(
            screen.queryByRole('button', { name: 'undo' }),
        ).not.toBeInTheDocument();
    });

    it.each([
        ['rebuilt', 'your plan is rebuilt'],
        ['rebuilding', 'your plan is being rebuilt'],
    ] as const)('confirms a save whose plan is %s', (plan, detail) => {
        renderBar({ count: 0, state: { phase: 'saved', plan } });

        expect(screen.getByRole('status')).toHaveTextContent('saved');
        expect(screen.getByText(detail)).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('counts again when something was changed while the save was out', () => {
        renderBar({ count: 1, state: { phase: 'saved', plan: null } });

        expect(screen.getByRole('status')).toHaveTextContent('1 change');
        expect(screen.getByRole('button', { name: 'save' })).toBeEnabled();
    });

    it.each([
        [1, 'your change is still here'],
        [3, 'your 3 changes are still here'],
    ])(
        'keeps %i after a failed save and offers another try',
        (count, detail) => {
            const { onSave } = renderBar({ count, state: { phase: 'failed' } });

            expect(screen.getByRole('alert')).toHaveTextContent("didn't save");
            expect(screen.getByText(detail)).toBeInTheDocument();

            fireEvent.click(screen.getByRole('button', { name: 'try again' }));
            expect(onSave).toHaveBeenCalledOnce();
        },
    );

    it('rides above the phone keyboard', () => {
        vi.stubGlobal(
            'visualViewport',
            Object.assign(new EventTarget(), {
                height: window.innerHeight - 300,
                offsetTop: 0,
                scale: 1,
            }),
        );
        renderBar();

        expect(
            screen.getByRole('region', { name: 'unsaved changes' }),
        ).toHaveStyle({ bottom: '308px' });
        vi.unstubAllGlobals();
    });
});
