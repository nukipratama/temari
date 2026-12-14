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

const renderPrint = vi.hoisted(() => vi.fn());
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
        ).toEqual(['broadsheet', 'ticket', 'topo plate', 'splits']);
        expect(
            screen.getByRole('button', { name: 'broadsheet' }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    it('redraws nothing when switching back to a print it already made', async () => {
        await openModal();
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));

        fireEvent.click(screen.getByRole('button', { name: 'ticket' }));
        fireEvent.click(screen.getByRole('button', { name: 'broadsheet' }));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));
    });

    it('redraws when a fact chip changes the print', async () => {
        await openModal();
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));

        fireEvent.click(screen.getByText('elevation'));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(8));
    });

    it('hides a chip for a fact the run does not have, rather than disabling it', async () => {
        await openModal({
            ...card,
            facts: makeCardFacts({ heart_rate: null, badges: [] }),
        });

        expect(screen.queryByText('HR')).not.toBeInTheDocument();
        expect(screen.queryByText('badges')).not.toBeInTheDocument();
        expect(screen.queryByText('one-liner')).not.toBeInTheDocument();
        expect(screen.getByText('weather')).toBeInTheDocument();
    });

    it('offers the one-liner chip off by default, and only when the flavor sentence exists', async () => {
        await openModal({
            ...card,
            facts: makeCardFacts({ flavor: 'Held the line.' }),
        });

        const chip = screen.getByText('one-liner').closest('button');
        expect(chip).toHaveAttribute('aria-pressed', 'false');
        expect(renderPrint).toHaveBeenCalledWith(
            expect.anything(),
            expect.objectContaining({ flavor: false }),
            expect.anything(),
        );

        fireEvent.click(screen.getByText('one-liner'));

        await waitFor(() =>
            expect(renderPrint).toHaveBeenCalledWith(
                expect.anything(),
                expect.objectContaining({ flavor: true }),
                expect.anything(),
            ),
        );
    });

    it('hides a chip for a fact the chosen style and aspect leave off the print', async () => {
        await openModal();

        fireEvent.click(screen.getByText('feed'));
        expect(screen.queryByText('badges')).not.toBeInTheDocument();
        expect(screen.getByText('HR')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'topo plate' }));
        expect(screen.queryByText('HR')).not.toBeInTheDocument();
        expect(screen.queryByText('elevation')).not.toBeInTheDocument();
        expect(screen.queryByText('badges')).not.toBeInTheDocument();
        expect(screen.getByText('weather')).toBeInTheDocument();

        fireEvent.click(screen.getByText('story'));
        expect(screen.getByText('badges')).toBeInTheDocument();
        expect(screen.getByText('HR')).toBeInTheDocument();
        expect(screen.getByText('elevation')).toBeInTheDocument();
    });

    it('offers the safe-zone note on a story and drops it on a feed', async () => {
        await openModal();

        expect(
            screen.getByText('shaded bands = what story apps cover'),
        ).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /feed/ }));

        await waitFor(() =>
            expect(
                screen.queryByText('shaded bands = what story apps cover'),
            ).not.toBeInTheDocument(),
        );
    });

    it('gives the close, kind and shape controls shared hit targets and press feedback', async () => {
        await openModal();

        expect(screen.getByRole('button', { name: 'close' })).toHaveClass(
            'min-h-11',
            'min-w-11',
            'pressable',
        );
        expect(screen.getByRole('button', { name: 'story' })).toHaveClass(
            'pressable',
        );
        expect(screen.getByRole('button', { name: 'feed' })).toHaveClass(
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
        expect(screen.getByRole('button', { name: 'ticket' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.keyDown(stage, { key: 'ArrowLeft' });
        expect(
            screen.getByRole('button', { name: 'broadsheet' }),
        ).toHaveAttribute('aria-pressed', 'true');

        // The ends hold: there is no fourth style to walk onto.
        fireEvent.keyDown(stage, { key: 'ArrowLeft' });
        expect(
            screen.getByRole('button', { name: 'broadsheet' }),
        ).toHaveAttribute('aria-pressed', 'true');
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

        expect(screen.getByRole('button', { name: 'ticket' })).toHaveAttribute(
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

        expect(screen.getByRole('button', { name: 'ticket' })).toHaveAttribute(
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

        expect(
            screen.getByRole('button', { name: 'broadsheet' }),
        ).toHaveAttribute('aria-pressed', 'true');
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

        expect(
            screen.getByRole('button', { name: 'broadsheet' }),
        ).toHaveAttribute('aria-pressed', 'true');

        fireEvent.touchEnd(stage, { touches: [], changedTouches: [second] });
        expect(
            screen.getByRole('button', { name: 'broadsheet' }),
        ).toHaveAttribute('aria-pressed', 'true');

        fireEvent.touchStart(stage, {
            touches: [{ identifier: 3, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchCancel(stage);
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 3, clientX: 100, clientY: 100 }],
        });

        expect(
            screen.getByRole('button', { name: 'broadsheet' }),
        ).toHaveAttribute('aria-pressed', 'true');

        fireEvent.touchStart(stage, {
            touches: [{ identifier: 4, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(stage, {
            changedTouches: [{ identifier: 4, clientX: 100, clientY: 105 }],
        });

        expect(screen.getByRole('button', { name: 'ticket' })).toHaveAttribute(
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
            await screen.findByRole('img', { name: 'stats column sticker' }),
        ).toBeInTheDocument();
    });

    it('shares the print itself as a file when the sheet takes one', async () => {
        const share = vi.fn().mockResolvedValue(undefined);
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
        expect(defined(files[0]).name).toBe('counter-kick-broadsheet.png');
    });

    it('falls back to the run link when the sheet will not take a file', async () => {
        const share = vi.fn().mockResolvedValue(undefined);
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
        expect(anchor.download).toBe('counter-kick-broadsheet.png');
    });

    it('closes on the close button', async () => {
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

    it('pins copy image as the lead action, with share and download as icons', async () => {
        await openModal();

        const copy = screen.getByRole('button', { name: 'copy image' });
        const bar = defined(copy.parentElement);
        expect(within(bar).getAllByRole('button')).toEqual([
            copy,
            screen.getByRole('button', { name: 'share' }),
            screen.getByRole('button', { name: 'download' }),
        ]);
        expect(screen.getByRole('button', { name: 'share' })).toHaveTextContent(
            '',
        );
        expect(
            screen.getByRole('button', { name: 'download' }),
        ).toHaveTextContent('');
        expect(defined(bar.parentElement)).toHaveClass('sticky', 'bottom-0');
    });

    it('switches to stickers: five thumbnails, the ink toggle, no shape', async () => {
        await openModal();
        expect(
            screen.queryByRole('group', { name: 'ink' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('group', { name: 'shape' }),
        ).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(9));
        expect(renderPrint).toHaveBeenNthCalledWith(
            5,
            expect.anything(),
            expect.anything(),
            { kind: 'sticker', style: 'stats', ink: 'white' },
        );
        const picker = screen.getByRole('group', { name: 'style' });
        expect(
            within(picker)
                .getAllByRole('button')
                .map((button) => button.getAttribute('aria-label')),
        ).toEqual([
            'stats column',
            'route + stats',
            'big figure',
            'trace + mark',
            'splits',
        ]);
        expect(screen.getByRole('group', { name: 'ink' })).toBeInTheDocument();
        expect(
            screen.queryByRole('group', { name: 'shape' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByText('shaded bands = what story apps cover'),
        ).not.toBeInTheDocument();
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
        await openModal({
            ...card,
            facts: makeCardFacts({ flavor: 'Held the line.' }),
        });
        expect(screen.getByText('one-liner')).toBeInTheDocument();
        expect(screen.getByText('HR')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        for (const chip of [
            'HR',
            'elevation',
            'weather',
            'badges',
            'one-liner',
        ]) {
            expect(screen.queryByText(chip)).not.toBeInTheDocument();
        }

        fireEvent.click(screen.getByRole('button', { name: 'card' }));
        expect(screen.getByText('one-liner')).toBeInTheDocument();
    });

    it('remembers the card and sticker picks apart', async () => {
        await openModal();
        fireEvent.click(screen.getByRole('button', { name: 'ticket' }));
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        fireEvent.click(screen.getByRole('button', { name: 'big figure' }));

        fireEvent.click(screen.getByRole('button', { name: 'card' }));
        expect(screen.getByRole('button', { name: 'ticket' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        expect(
            screen.getByRole('button', { name: 'big figure' }),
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
        expect(anchor.download).toBe('counter-kick-stats-black.png');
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

    it('hides both route-led stickers for a run with no route', async () => {
        await openModal({ ...card, facts: makeCardFacts({ polyline: null }) });
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(7));
        const picker = screen.getByRole('group', { name: 'style' });
        expect(
            within(picker)
                .getAllByRole('button')
                .map((button) => button.getAttribute('aria-label')),
        ).toEqual(['stats column', 'big figure', 'splits']);
        expect(
            renderPrint.mock.calls.slice(4).map((call) => call[2].style),
        ).toEqual(['stats', 'figure', 'splitbars']);
    });

    it('falls back to the stats column when the next run has no route for the picked sticker', async () => {
        const { rerender } = render(
            <ShareCardModal open card={card} onClose={vi.fn()} />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));
        fireEvent.click(screen.getByRole('button', { name: 'trace + mark' }));

        rerender(
            <ShareCardModal
                open
                card={{ ...card, facts: makeCardFacts({ polyline: null }) }}
                onClose={vi.fn()}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'stats column' }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    it('offers the one-liner as its own sticker only when the run has a flavor line', async () => {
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
            'stats column',
            'route + stats',
            'big figure',
            'trace + mark',
            'one-liner',
            'splits',
        ]);

        fireEvent.click(
            within(picker).getByRole('button', { name: 'one-liner' }),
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
                splits_unavailable: 'treadmill run',
            }),
        });
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(3));

        for (const kind of ['card', 'sticker']) {
            fireEvent.click(screen.getByRole('button', { name: kind }));
            const picker = screen.getByRole('group', { name: 'style' });
            const off = within(picker).getByRole('button', {
                name: 'splits: treadmill run',
            });

            expect(off).toHaveAttribute('aria-disabled', 'true');
            expect(off).toHaveAttribute('title', 'treadmill run');
            expect(
                screen.getByText('splits are off: treadmill run'),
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

    it('hides the one-liner sticker when the run has no flavor line', async () => {
        await openModal();
        fireEvent.click(screen.getByRole('button', { name: 'sticker' }));

        expect(
            screen.queryByRole('button', { name: 'one-liner' }),
        ).not.toBeInTheDocument();
    });
});
