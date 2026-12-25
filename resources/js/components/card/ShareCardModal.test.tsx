import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Print } from '@/lib/card/print';

import { makeCardFacts } from '@/test/cardFacts';
import { defined } from '@/test/defined';

import ShareCardModal, { type ShareCardTarget } from './ShareCardModal';

// jsdom implements neither of these.
(globalThis as unknown as { ClipboardItem: unknown }).ClipboardItem = class {
    constructor(public data: Record<string, Blob | Promise<Blob>>) {}
};

const renderPrint = vi.hoisted(() =>
    vi.fn<(typeof import('@/lib/card/print'))['renderPrint']>(),
);
vi.mock('@/lib/card/print', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/card/print')>()),
    renderPrint,
}));

function print(url = 'blob:print'): Print {
    return {
        blob: new Blob(['png'], { type: 'image/png' }),
        url,
        width: 1080,
        height: 1920,
    };
}

const card: ShareCardTarget = {
    name: 'Counter Kick',
    facts: makeCardFacts(),
    shareUrl: '/activities/7',
    quote: 'that last kilometre was yours.',
};

async function openModal(target: ShareCardTarget = card) {
    render(<ShareCardModal open card={target} onClose={vi.fn()} />);
    await waitFor(() =>
        expect(screen.getAllByRole('img').length).toBeGreaterThan(0),
    );
}

beforeEach(() => {
    renderPrint.mockReset();
    renderPrint.mockResolvedValue(print());
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:stub');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
});

afterEach(async () => {
    cleanup();
    await act(() => new Promise((resolve) => setTimeout(resolve, 20)));
    vi.restoreAllMocks();
    for (const key of ['share', 'canShare', 'clipboard'] as const) {
        Object.defineProperty(navigator, key, {
            value: undefined,
            configurable: true,
        });
    }
});

describe('ShareCardModal', () => {
    it('renders nothing without a card', () => {
        const { container } = render(
            <ShareCardModal open card={null} onClose={vi.fn()} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('opens on cards and draws all four, one per thumbnail', async () => {
        await openModal();

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));
        expect(screen.getByRole('button', { name: 'card' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        const picker = screen.getByRole('group', { name: 'style' });
        expect(
            within(picker)
                .getAllByRole('button')
                .map((button) => button.getAttribute('aria-label')),
        ).toEqual(['run', 'pass', 'map', 'splits']);
        expect(screen.getByRole('button', { name: 'run' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('redraws nothing when switching back to a print it already made', async () => {
        await openModal();
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));

        fireEvent.click(screen.getByRole('button', { name: 'pass' }));
        fireEvent.click(screen.getByRole('button', { name: 'run' }));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));
    });

    it('redraws every card that prints a fact when its chip flips', async () => {
        await openModal();
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));

        fireEvent.click(screen.getByText('heart rate'));
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(8));

        fireEvent.click(screen.getByText('climb'));
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(11));
    });

    it('hides a chip for a fact the run does not have, rather than disabling it', async () => {
        await openModal({
            ...card,
            facts: makeCardFacts({ heart_rate: null }),
        });

        expect(screen.queryByText('heart rate')).not.toBeInTheDocument();
        expect(screen.getByText('weather')).toBeInTheDocument();
    });

    it('opens with the three extras on and no chip for the badges or the caption', async () => {
        await openModal({
            ...card,
            facts: makeCardFacts({ flavor: 'Held the line.' }),
        });

        for (const chip of ['heart rate', 'climb', 'weather']) {
            expect(screen.getByText(chip)).toHaveAttribute(
                'aria-pressed',
                'true',
            );
        }
        expect(screen.queryByText('badges')).not.toBeInTheDocument();
        expect(screen.queryByText("temari's line")).not.toBeInTheDocument();
        expect(renderPrint).toHaveBeenCalledWith(
            expect.anything(),
            { hr: true, elevation: true, weather: true },
            expect.anything(),
        );
    });

    it('hides a chip for a fact the chosen style leaves off the print', async () => {
        await openModal();
        expect(screen.getByText('climb')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'splits' }));
        expect(screen.queryByText('climb')).not.toBeInTheDocument();
        expect(screen.queryByText('weather')).not.toBeInTheDocument();
        expect(screen.getByText('heart rate')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'map' }));
        expect(screen.getByText('climb')).toBeInTheDocument();
        expect(screen.getByText('weather')).toBeInTheDocument();
    });

    it('offers one layout per card: no shape switch and no story-app note', async () => {
        await openModal();

        expect(
            screen.queryByRole('group', { name: 'shape' }),
        ).not.toBeInTheDocument();
        expect(screen.queryByText(/story app/)).not.toBeInTheDocument();
        expect(renderPrint).toHaveBeenCalledWith(
            expect.anything(),
            expect.anything(),
            { kind: 'card', style: 'run' },
        );
    });

    it('gives the close and kind controls shared hit targets and press feedback', async () => {
        await openModal();

        expect(screen.getByRole('button', { name: 'close' })).toHaveClass(
            'min-h-11',
            'min-w-11',
            'pressable',
        );
        for (const kind of ['card', 'sticker']) {
            expect(screen.getByRole('button', { name: kind })).toHaveClass(
                'min-h-11',
                'pressable',
            );
        }
    });

    it('walks the cards with the arrow keys', async () => {
        await openModal();
        const stage = screen.getByRole('toolbar', { name: 'print style' });

        fireEvent.keyDown(stage, { key: 'ArrowRight' });
        expect(screen.getByRole('button', { name: 'pass' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.keyDown(stage, { key: 'ArrowLeft' });
        expect(screen.getByRole('button', { name: 'run' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        // The ends hold: there is no style before the first.
        fireEvent.keyDown(stage, { key: 'ArrowLeft' });
        expect(screen.getByRole('button', { name: 'run' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('swipes between prints', async () => {
        await openModal();
        const stage = screen.getByRole('toolbar', { name: 'print style' });

        fireEvent.touchStart(stage, {
            touches: [{ identifier: 1, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 1, clientX: 100, clientY: 105 }],
        });

        expect(screen.getByRole('button', { name: 'pass' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        // A nudge too small to be a swipe leaves the pick where it was.
        fireEvent.touchStart(stage, {
            touches: [{ identifier: 2, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 2, clientX: 190, clientY: 100 }],
        });

        expect(screen.getByRole('button', { name: 'pass' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('does not treat vertical or diagonal-dominant movement as a swipe', async () => {
        await openModal();
        const stage = screen.getByRole('toolbar', { name: 'print style' });

        fireEvent.touchStart(stage, {
            touches: [{ identifier: 1, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 1, clientX: 155, clientY: 300 }],
        });

        fireEvent.touchStart(stage, {
            touches: [{ identifier: 2, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 2, clientX: 99, clientY: 201 }],
        });

        expect(screen.getByRole('button', { name: 'run' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('abandons a swipe when a second finger joins and resets cancellation', async () => {
        await openModal();
        const stage = screen.getByRole('toolbar', { name: 'print style' });
        const first = { identifier: 1, clientX: 200, clientY: 100 };
        const second = { identifier: 2, clientX: 100, clientY: 100 };

        fireEvent.touchStart(stage, { touches: [first] });
        fireEvent.touchStart(stage, { touches: [first, second] });
        fireEvent.touchEnd(stage, {
            touches: [second],
            changedTouches: [{ identifier: 1, clientX: 100, clientY: 105 }],
        });

        expect(screen.getByRole('button', { name: 'run' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.touchEnd(stage, { touches: [], changedTouches: [second] });
        expect(screen.getByRole('button', { name: 'run' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.touchStart(stage, {
            touches: [{ identifier: 3, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchCancel(stage);
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 3, clientX: 100, clientY: 100 }],
        });

        expect(screen.getByRole('button', { name: 'run' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.touchStart(stage, {
            touches: [{ identifier: 4, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 4, clientX: 100, clientY: 105 }],
        });

        expect(screen.getByRole('button', { name: 'pass' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('offers a retry when a print cannot be made', async () => {
        renderPrint.mockRejectedValue(new Error('boom'));
        render(<ShareCardModal open card={card} onClose={vi.fn()} />);

        await waitFor(() =>
            expect(
                screen.getAllByText("couldn't make the print.").length,
            ).toBeGreaterThan(0),
        );

        renderPrint.mockResolvedValue(print());
        fireEvent.click(defined(screen.getAllByText('try again')[0]));

        await waitFor(() =>
            expect(screen.getAllByRole('img').length).toBeGreaterThan(0),
        );
    });

    it('offers a retry when a sticker cannot be made', async () => {
        await openModal();
        renderPrint.mockRejectedValue(new Error('boom'));
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        expect(
            await screen.findByText("couldn't make the print."),
        ).toBeInTheDocument();

        renderPrint.mockResolvedValue(print());
        fireEvent.click(screen.getByText('try again'));

        expect(
            await screen.findByRole('img', { name: 'ring sticker' }),
        ).toBeInTheDocument();
    });

    it('shares the print itself as a file when the sheet takes one', async () => {
        const share = vi
            .fn<(data: ShareData) => Promise<void>>()
            .mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'share', {
            value: share,
            configurable: true,
        });
        Object.defineProperty(navigator, 'canShare', {
            value: () => true,
            configurable: true,
        });
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'share' }));

        await waitFor(() => expect(share).toHaveBeenCalled());
        const files = defined(share.mock.calls[0])[0].files as File[];
        expect(defined(files[0]).type).toBe('image/png');
        expect(defined(files[0]).name).toBe('counter-kick-run.png');
    });

    it.each([
        {
            outcome: 'stays quiet when the athlete closes the sheet',
            error: new DOMException('cancelled', 'AbortError'),
            message: null,
        },
        {
            outcome: 'stays quiet when a second tap finds it open',
            error: new DOMException('pending', 'InvalidStateError'),
            message: null,
        },
        {
            outcome: 'says so when the sheet fails',
            error: new DOMException('denied', 'NotAllowedError'),
            message: "couldn't share the print. try download instead.",
        },
    ])('opens one share sheet and $outcome', async ({ error, message }) => {
        const share = vi
            .fn<(data: ShareData) => Promise<void>>()
            .mockRejectedValue(error);
        Object.defineProperty(navigator, 'share', {
            value: share,
            configurable: true,
        });
        Object.defineProperty(navigator, 'canShare', {
            value: () => true,
            configurable: true,
        });
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'share' }));
        await act(() => new Promise((resolve) => setTimeout(resolve, 0)));

        expect(share).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('status')?.textContent ?? null).toBe(message);
    });

    it('falls back to the run link when the sheet will not take a file', async () => {
        const share = vi
            .fn<(data: ShareData) => Promise<void>>()
            .mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'share', {
            value: share,
            configurable: true,
        });
        Object.defineProperty(navigator, 'canShare', {
            value: () => false,
            configurable: true,
        });
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'share' }));

        await waitFor(() => expect(share).toHaveBeenCalled());
        expect(defined(share.mock.calls[0])[0].url).toBe('/activities/7');
    });

    it('copies the link when the browser has no share sheet at all', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText },
            configurable: true,
        });
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'share' }));

        await waitFor(() =>
            expect(writeText).toHaveBeenCalledWith('/activities/7'),
        );
        expect(await screen.findByText('run link copied.')).toBeInTheDocument();
    });

    it('says so when the browser can neither share nor copy', async () => {
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'share' }));

        expect(
            await screen.findByText("this browser can't share."),
        ).toBeInTheDocument();
    });

    it('copies the print image itself', async () => {
        const write = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            value: { write },
            configurable: true,
        });
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'copy image' }));

        await waitFor(() => expect(write).toHaveBeenCalled());
        expect(await screen.findByText('print copied.')).toBeInTheDocument();
    });

    it('says so when the clipboard refuses the image', async () => {
        const write = vi.fn().mockRejectedValue(new Error('denied'));
        Object.defineProperty(navigator, 'clipboard', {
            value: { write },
            configurable: true,
        });
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'copy image' }));

        expect(
            await screen.findByText(
                "couldn't copy the print. try share instead.",
            ),
        ).toBeInTheDocument();
    });

    it('says so when the browser cannot copy an image at all', async () => {
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'copy image' }));

        expect(
            await screen.findByText(
                "this browser can't copy images. use share instead.",
            ),
        ).toBeInTheDocument();
    });

    it('downloads the print under the run and style name', async () => {
        const click = vi.fn();
        const anchor = { href: '', download: '', click };
        vi.spyOn(document, 'createElement').mockImplementation(
            (tag: string) =>
                (tag === 'a'
                    ? anchor
                    : document.createElementNS(
                          'http://www.w3.org/1999/xhtml',
                          tag,
                      )) as HTMLElement,
        );
        await openModal();

        fireEvent.click(screen.getByRole('button', { name: 'download' }));

        expect(click).toHaveBeenCalled();
        expect(anchor.download).toBe('counter-kick-run.png');
    });

    it('closes on the close button', () => {
        const onClose = vi.fn();
        render(<ShareCardModal open card={card} onClose={onClose} />);

        fireEvent.click(screen.getByRole('button', { name: 'close' }));

        expect(onClose).toHaveBeenCalled();
    });

    it('closes on Back without leaving the run', async () => {
        window.history.pushState({ page: 'run' }, '');
        const onClose = vi.fn();
        const pageSawBack = vi.fn();
        window.addEventListener('popstate', pageSawBack);
        render(<ShareCardModal open card={card} onClose={onClose} />);

        window.history.back();
        await waitFor(() => expect(onClose).toHaveBeenCalledOnce());

        expect(pageSawBack).not.toHaveBeenCalled();
        window.removeEventListener('popstate', pageSawBack);
    });

    it('is a modal dialog named for what it does', () => {
        render(<ShareCardModal open card={card} onClose={vi.fn()} />);

        expect(
            screen.getByRole('dialog', { name: 'share this run' }),
        ).toHaveAttribute('aria-modal', 'true');
    });

    it('pins share as the lead action, with copy and download as icons', async () => {
        await openModal();

        const share = screen.getByRole('button', { name: 'share' });
        const copy = screen.getByRole('button', { name: 'copy image' });
        const download = screen.getByRole('button', { name: 'download' });
        const bar = defined(share.parentElement);
        expect(within(bar).getAllByRole('button')).toEqual([
            share,
            copy,
            download,
        ]);
        expect(share).toHaveTextContent('share');
        expect(download).toHaveTextContent(/^$/);
        expect(copy).toHaveTextContent(/^$/);
        expect(defined(bar.parentElement)).toHaveClass('sticky', 'bottom-0');
    });

    it('switches to stickers: five thumbnails and the ink toggle', async () => {
        await openModal();
        expect(
            screen.queryByRole('group', { name: 'ink' }),
        ).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(9));
        expect(renderPrint).toHaveBeenNthCalledWith(
            5,
            expect.anything(),
            expect.anything(),
            { kind: 'sticker', style: 'ring', ink: 'white' },
        );
        const picker = screen.getByRole('group', { name: 'style' });
        expect(
            within(picker)
                .getAllByRole('button')
                .map((button) => button.getAttribute('aria-label')),
        ).toEqual([
            'ring',
            'three numbers',
            'big number',
            'route + place',
            'splits',
        ]);
        expect(screen.getByRole('group', { name: 'ink' })).toBeInTheDocument();
    });

    it('draws the stickers again in the other ink, behind a matching checkerboard', async () => {
        await openModal();
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(9));
        const stage = screen.getByRole('toolbar', { name: 'print style' });
        expect(stage.style.backgroundColor).toBe('var(--color-sky)');

        fireEvent.click(screen.getByRole('button', { name: 'black ink' }));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(14));
        expect(renderPrint).toHaveBeenLastCalledWith(
            expect.anything(),
            expect.anything(),
            expect.objectContaining({ kind: 'sticker', ink: 'black' }),
        );
        expect(stage.style.backgroundColor).toBe('var(--color-cream)');
    });

    it('shows no fact chips for a sticker, since no sticker follows them', async () => {
        await openModal();
        expect(screen.getByText('heart rate')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        for (const chip of ['heart rate', 'climb', 'weather']) {
            expect(screen.queryByText(chip)).not.toBeInTheDocument();
        }

        fireEvent.click(screen.getByRole('button', { name: 'card' }));
        expect(screen.getByText('heart rate')).toBeInTheDocument();
    });

    it('remembers the card and sticker picks apart', async () => {
        await openModal();
        fireEvent.click(screen.getByRole('button', { name: 'pass' }));
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        fireEvent.click(screen.getByRole('button', { name: 'big number' }));

        fireEvent.click(screen.getByRole('button', { name: 'card' }));
        expect(screen.getByRole('button', { name: 'pass' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        expect(
            screen.getByRole('button', { name: 'big number' }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    it('copies and downloads a sticker under its style and ink', async () => {
        const write = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            value: { write },
            configurable: true,
        });
        const click = vi.fn();
        const anchor = { href: '', download: '', click };
        await openModal();
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        fireEvent.click(screen.getByRole('button', { name: 'black ink' }));
        await waitFor(() =>
            expect(
                screen.getByRole('button', { name: 'copy image' }),
            ).toBeEnabled(),
        );

        fireEvent.click(screen.getByRole('button', { name: 'copy image' }));
        await waitFor(() => expect(write).toHaveBeenCalled());
        const [item] = defined(write.mock.calls[0])[0] as Array<{
            data: Record<string, Blob>;
        }>;
        expect(Object.keys(defined(item).data)).toEqual(['image/png']);
        expect(await screen.findByText('sticker copied.')).toBeInTheDocument();

        vi.spyOn(document, 'createElement').mockImplementation(
            (tag: string) =>
                (tag === 'a'
                    ? anchor
                    : document.createElementNS(
                          'http://www.w3.org/1999/xhtml',
                          tag,
                      )) as HTMLElement,
        );
        fireEvent.click(screen.getByRole('button', { name: 'download' }));
        expect(anchor.download).toBe('counter-kick-ring-black.png');
    });

    it('walks the stickers with the arrow keys', async () => {
        await openModal();
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        const stage = screen.getByRole('toolbar', { name: 'print style' });

        fireEvent.keyDown(stage, { key: 'ArrowRight' });
        fireEvent.keyDown(stage, { key: 'ArrowRight' });
        fireEvent.keyDown(stage, { key: 'ArrowRight' });
        fireEvent.keyDown(stage, { key: 'ArrowRight' });
        fireEvent.keyDown(stage, { key: 'ArrowRight' });

        expect(screen.getByRole('button', { name: 'splits' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('hides the map card and the route sticker for a run with no route', async () => {
        await openModal({ ...card, facts: makeCardFacts({ polyline: null }) });
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(7));
        expect(
            renderPrint.mock.calls.slice(0, 3).map((call) => call[2].style),
        ).toEqual(['run', 'pass', 'splits']);
        const picker = screen.getByRole('group', { name: 'style' });
        expect(
            within(picker)
                .getAllByRole('button')
                .map((button) => button.getAttribute('aria-label')),
        ).toEqual(['ring', 'three numbers', 'big number', 'splits']);
        expect(
            renderPrint.mock.calls.slice(3).map((call) => call[2].style),
        ).toEqual(['ring', 'stats', 'figure', 'splitbars']);
    });

    it('falls back to the ring when the next run has no route for the picked sticker', () => {
        const { rerender } = render(
            <ShareCardModal open card={card} onClose={vi.fn()} />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        fireEvent.click(screen.getByRole('button', { name: 'route + place' }));

        rerender(
            <ShareCardModal
                open
                card={{ ...card, facts: makeCardFacts({ polyline: null }) }}
                onClose={vi.fn()}
            />,
        );

        expect(screen.getByRole('button', { name: 'ring' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it("offers temari's line as its own sticker only when the run has one", async () => {
        await openModal({
            ...card,
            facts: makeCardFacts({ flavor: 'Held the line.' }),
        });
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        const picker = screen.getByRole('group', { name: 'style' });
        expect(
            within(picker)
                .getAllByRole('button')
                .map((button) => button.getAttribute('aria-label')),
        ).toEqual([
            'ring',
            'three numbers',
            'big number',
            'route + place',
            "temari's line",
            'splits',
        ]);

        fireEvent.click(
            within(picker).getByRole('button', { name: "temari's line" }),
        );
        await waitFor(() =>
            expect(renderPrint).toHaveBeenCalledWith(
                expect.anything(),
                expect.anything(),
                { kind: 'sticker', style: 'line', ink: 'white' },
            ),
        );
    });

    it('greys the splits style out with its reason when the run has no splits', async () => {
        await openModal({
            ...card,
            facts: makeCardFacts({
                splits: null,
                splits_unavailable: 'no km splits',
            }),
        });
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(3));

        for (const kind of ['card', 'sticker']) {
            fireEvent.click(screen.getByRole('button', { name: kind }));
            const picker = screen.getByRole('group', { name: 'style' });
            const off = within(picker).getByRole('button', {
                name: 'splits: no km splits',
            });

            expect(off).toHaveAttribute('aria-disabled', 'true');
            expect(off).toHaveAttribute('title', 'no km splits');
            expect(
                screen.getByText('splits are off: no km splits'),
            ).toBeInTheDocument();

            fireEvent.click(off);
            expect(off).not.toHaveAttribute('aria-pressed');
        }
        expect(
            renderPrint.mock.calls.map((call) => call[2].style),
        ).not.toContain('splits');
        expect(
            renderPrint.mock.calls.map((call) => call[2].style),
        ).not.toContain('splitbars');
    });

    it('offers the splits style live, with no reason line, when the run has splits', async () => {
        await openModal();

        expect(
            screen.getByRole('button', { name: 'splits' }),
        ).not.toHaveAttribute('aria-disabled');
        expect(screen.queryByText(/splits are off/)).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'splits' }));
        expect(screen.getByRole('button', { name: 'splits' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it("hides temari's line sticker when the run has none", async () => {
        await openModal();
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        expect(
            screen.queryByRole('button', { name: "temari's line" }),
        ).not.toBeInTheDocument();
    });
});
