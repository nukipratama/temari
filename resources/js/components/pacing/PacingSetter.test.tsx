import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { TEN_K_PACING } from '@/components/catalogue/fixtures';
import { defined } from '@/test/defined';

import PacingSetter from './PacingSetter';

function renderSetter(position = -1) {
    return render(
        <PacingSetter
            position={position}
            byPosition={TEN_K_PACING}
            url="/race/7/pacing"
            only={['pacing', 'flash']}
        />,
    );
}

function slider(): HTMLElement {
    return screen.getByRole('slider', { name: 'pacing' });
}

function patchOptions(): {
    onSuccess: () => void;
    onError: (errors: Record<string, string>) => void;
} {
    return defined(vi.mocked(router.patch).mock.calls[0])[2] as never;
}

describe('PacingSetter', () => {
    beforeEach(() => {
        vi.mocked(router.patch).mockReset();
    });

    it('opens on the saved position with its spread, halves and splits', () => {
        renderSetter();

        expect(slider()).toHaveValue('-1');
        expect(slider()).toHaveAttribute('min', '-6');
        expect(slider()).toHaveAttribute('max', '6');
        expect(slider()).toHaveAttribute(
            'aria-valuetext',
            'start slower, −0.5%',
        );
        expect(screen.getByText('−0.5%')).toBeInTheDocument();
        expect(screen.getByText('30:35 / 30:25')).toBeInTheDocument();
        expect(
            screen.getByRole('listitem', { name: 'km 1, 6:08/km' }),
        ).toBeInTheDocument();
    });

    it('previews each position while dragging and saves once the drag ends', () => {
        renderSetter();

        fireEvent.change(slider(), { target: { value: '3' } });

        expect(screen.getByText('+1.5%')).toBeInTheDocument();
        expect(screen.getByText('30:16 / 30:44')).toBeInTheDocument();
        expect(
            screen.getByRole('listitem', { name: 'km 1, 6:01/km' }),
        ).toBeInTheDocument();
        expect(router.patch).not.toHaveBeenCalled();

        fireEvent.pointerUp(slider());

        expect(router.patch).toHaveBeenCalledWith(
            '/race/7/pacing',
            { position: 3 },
            expect.objectContaining({
                preserveScroll: true,
                only: ['pacing', 'flash'],
            }),
        );
    });

    it('saves a keyboard step when the key comes up', () => {
        renderSetter();

        fireEvent.change(slider(), { target: { value: '0' } });
        fireEvent.keyUp(slider(), { key: 'ArrowRight' });

        expect(screen.getByText('even')).toBeInTheDocument();
        expect(router.patch).toHaveBeenCalledWith(
            '/race/7/pacing',
            { position: 0 },
            expect.anything(),
        );
    });

    it('saves nothing when the drag ends where it started', () => {
        renderSetter();

        fireEvent.pointerUp(slider());

        expect(router.patch).not.toHaveBeenCalled();
    });

    it("shows the server's refusal and returns to the saved position, clearing it once a save lands", () => {
        renderSetter();

        fireEvent.change(slider(), { target: { value: '2' } });
        fireEvent.pointerUp(slider());
        act(() =>
            patchOptions().onError({
                position: 'This race is over, so its pacing is fixed.',
            }),
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This race is over, so its pacing is fixed.',
        );
        expect(slider()).toHaveValue('-1');

        act(() => patchOptions().onSuccess());

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('returns to the saved position on an error with no message', () => {
        renderSetter();

        fireEvent.change(slider(), { target: { value: '2' } });
        fireEvent.pointerUp(slider());
        act(() => patchOptions().onError({}));

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(slider()).toHaveValue('-1');
    });

    it('returns to the saved position when a save lands without moving it', () => {
        renderSetter();

        fireEvent.change(slider(), { target: { value: '2' } });
        fireEvent.pointerUp(slider());
        act(() => patchOptions().onSuccess());

        expect(slider()).toHaveValue('-1');
        expect(screen.getByText('−0.5%')).toBeInTheDocument();
    });

    it('moves to a new saved position when the server sends one', () => {
        const { rerender } = renderSetter();

        fireEvent.change(slider(), { target: { value: '5' } });
        rerender(
            <PacingSetter
                position={4}
                byPosition={TEN_K_PACING}
                url="/race/7/pacing"
                only={['pacing', 'flash']}
            />,
        );

        expect(slider()).toHaveValue('4');
    });

    it('draws no splits for a position the server did not send', () => {
        render(
            <PacingSetter
                position={-1}
                byPosition={{}}
                url="/race/7/pacing"
                only={['pacing']}
            />,
        );

        expect(screen.queryAllByRole('listitem')).toHaveLength(0);
    });
});
