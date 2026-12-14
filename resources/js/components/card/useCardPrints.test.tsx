import { act, renderHook, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Print } from '@/lib/card/print';

import {
    ALL_FACTS,
    CARD_STYLES,
    DEFAULT_FACTS,
    STICKER_STYLES,
    type CardOptions,
    type PrintKind,
    type StickerInk,
} from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';
import { defined } from '@/test/defined';

import { useCardPrints } from './useCardPrints';

const renderPrint = vi.hoisted(() => vi.fn());
vi.mock('@/lib/card/print', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/card/print')>()),
    renderPrint,
}));

let issued = 0;

function print(): Print {
    issued += 1;
    return {
        blob: new Blob(['png'], { type: 'image/png' }),
        url: `blob:print-${issued}`,
        width: 1080,
        height: 1920,
    };
}

const facts = makeCardFacts({
    splits: null,
    splits_unavailable: 'under 3 km',
});
const UNSPLIT_CARDS = CARD_STYLES.filter((style) => style !== 'splits');

beforeEach(() => {
    issued = 0;
    renderPrint.mockReset();
    renderPrint.mockImplementation(async () => print());
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
});

afterEach(() => vi.restoreAllMocks());

describe('useCardPrints', () => {
    it('draws the style on screen first, then its neighbours', async () => {
        renderHook(() =>
            useCardPrints(facts, ALL_FACTS, 'card', 'topo', 'story', 'white'),
        );

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(3));
        expect(renderPrint.mock.calls.map((call) => call[2].style)).toEqual([
            'topo',
            'broadsheet',
            'ticket',
        ]);
    });

    it('memoises a drawn print and never draws that tuple twice', async () => {
        const { result, rerender } = renderHook(
            ({ aspect }: { aspect: 'story' | 'feed' }) =>
                useCardPrints(
                    facts,
                    ALL_FACTS,
                    'card',
                    'broadsheet',
                    aspect,
                    'white',
                ),
            {
                initialProps: { aspect: 'story' } as {
                    aspect: 'story' | 'feed';
                },
            },
        );

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(3));

        rerender({ aspect: 'feed' });
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(6));

        rerender({ aspect: 'story' });
        await waitFor(() =>
            expect(result.current.states.broadsheet?.print).not.toBeNull(),
        );
        expect(renderPrint).toHaveBeenCalledTimes(6);
    });

    it('keeps a print whose pass was superseded, so switching back is a lookup', async () => {
        let release: (() => void) | null = null;
        renderPrint.mockImplementationOnce(
            () =>
                new Promise((resolve) => {
                    release = () => resolve(print());
                }),
        );
        const { result, rerender } = renderHook(
            ({ aspect }: { aspect: 'story' | 'feed' }) =>
                useCardPrints(
                    facts,
                    ALL_FACTS,
                    'card',
                    'broadsheet',
                    aspect,
                    'white',
                ),
            {
                initialProps: { aspect: 'story' } as {
                    aspect: 'story' | 'feed';
                },
            },
        );

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(1));
        rerender({ aspect: 'feed' });
        act(() => release?.());
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));

        const drawn = renderPrint.mock.calls.length;
        rerender({ aspect: 'story' });
        await waitFor(() =>
            expect(result.current.states.broadsheet?.print).not.toBeNull(),
        );
        // Only the two story neighbours are left to draw; the print the
        // superseded pass finished is not drawn a second time.
        expect(renderPrint).toHaveBeenCalledTimes(drawn + 2);
    });

    it('shows a memoised print on the very render that switches back to it', async () => {
        const { result, rerender } = renderHook(
            ({ aspect }: { aspect: 'story' | 'feed' }) =>
                useCardPrints(
                    facts,
                    ALL_FACTS,
                    'card',
                    'broadsheet',
                    aspect,
                    'white',
                ),
            {
                initialProps: { aspect: 'story' } as {
                    aspect: 'story' | 'feed';
                },
            },
        );

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(3));
        const story = result.current.states.broadsheet?.print;
        expect(story).not.toBeNull();
        rerender({ aspect: 'feed' });
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(6));

        rerender({ aspect: 'story' });

        expect(result.current.states.broadsheet?.print).toBe(story);
    });

    it('draws nothing at all without facts', () => {
        renderHook(() =>
            useCardPrints(null, ALL_FACTS, 'card', 'ticket', 'story', 'white'),
        );

        expect(renderPrint).not.toHaveBeenCalled();
    });

    it('marks a style failed and redraws it on retry', async () => {
        renderPrint.mockRejectedValue(new Error('boom'));
        const { result } = renderHook(() =>
            useCardPrints(
                facts,
                ALL_FACTS,
                'card',
                'broadsheet',
                'story',
                'white',
            ),
        );

        await waitFor(() =>
            expect(result.current.states.broadsheet?.failed).toBe(true),
        );

        renderPrint.mockImplementation(async () => print());
        act(() => result.current.retry());

        await waitFor(() =>
            expect(result.current.states.broadsheet?.print).not.toBeNull(),
        );
        expect(result.current.states.broadsheet?.failed).toBe(false);
    });

    it('releases every object url it held when the popup goes', async () => {
        const { unmount } = renderHook(() =>
            useCardPrints(
                facts,
                ALL_FACTS,
                'card',
                'broadsheet',
                'story',
                'white',
            ),
        );

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(3));
        unmount();

        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(3);
    });

    it('revokes the oldest tuples once the memo outgrows four tuples of prints', async () => {
        const tuples: CardOptions[] = [
            { ...ALL_FACTS, hr: false },
            { ...ALL_FACTS, elevation: false },
            { ...ALL_FACTS, weather: false },
            { ...ALL_FACTS, badges: false },
            { ...ALL_FACTS, hr: false, elevation: false },
            { ...ALL_FACTS, hr: false, weather: false },
        ];
        const { result, rerender } = renderHook(
            ({ options }: { options: CardOptions }) =>
                useCardPrints(
                    facts,
                    options,
                    'card',
                    'broadsheet',
                    'story',
                    'white',
                ),
            { initialProps: { options: defined(tuples[0]) } },
        );
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(3));

        for (const [index, options] of tuples.slice(1).entries()) {
            rerender({ options });
            await waitFor(() =>
                expect(renderPrint).toHaveBeenCalledTimes(
                    (index + 2) * UNSPLIT_CARDS.length,
                ),
            );
        }
        await waitFor(() =>
            expect(result.current.states.topo?.print).not.toBeNull(),
        );

        const revoked = vi
            .mocked(URL.revokeObjectURL)
            .mock.calls.map(([url]) => url);
        expect(revoked).toEqual([
            'blob:print-1',
            'blob:print-2',
            'blob:print-3',
            'blob:print-4',
            'blob:print-5',
            'blob:print-6',
        ]);
        for (const each of UNSPLIT_CARDS) {
            const url = result.current.states[each]?.print?.url;
            expect(url).toEqual(expect.any(String));
            expect(revoked).not.toContain(url);
        }
    });

    it('draws the four stickers for the ink on screen, current sticker first', async () => {
        renderHook(() =>
            useCardPrints(
                facts,
                ALL_FACTS,
                'sticker',
                'figure',
                'story',
                'black',
            ),
        );

        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));
        expect(renderPrint.mock.calls.map((call) => call[2])).toEqual([
            { kind: 'sticker', style: 'figure', ink: 'black' },
            { kind: 'sticker', style: 'stats', ink: 'black' },
            { kind: 'sticker', style: 'route', ink: 'black' },
            { kind: 'sticker', style: 'trace', ink: 'black' },
        ]);
    });

    it('keys a sticker by its ink and leaves it alone when a card chip flips', async () => {
        const { result, rerender } = renderHook(
            ({ ink, options }: { ink: StickerInk; options: CardOptions }) =>
                useCardPrints(facts, options, 'sticker', 'stats', 'story', ink),
            {
                initialProps: {
                    ink: 'white' as StickerInk,
                    options: ALL_FACTS,
                },
            },
        );
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(4));

        rerender({ ink: 'black', options: ALL_FACTS });
        await waitFor(() => expect(renderPrint).toHaveBeenCalledTimes(8));

        rerender({ ink: 'black', options: DEFAULT_FACTS });
        await waitFor(() =>
            expect(result.current.states.stats?.print).not.toBeNull(),
        );
        expect(renderPrint).toHaveBeenCalledTimes(8);
    });

    it('switches between cards and stickers without redrawing either', async () => {
        const voiced = makeCardFacts({ flavor: 'Held the line.' });
        const { result, rerender } = renderHook(
            ({ kind }: { kind: PrintKind }) =>
                useCardPrints(
                    voiced,
                    ALL_FACTS,
                    kind,
                    kind === 'card' ? 'ticket' : 'trace',
                    'story',
                    'white',
                ),
            { initialProps: { kind: 'card' as PrintKind } },
        );
        await waitFor(() =>
            expect(renderPrint).toHaveBeenCalledTimes(CARD_STYLES.length),
        );

        rerender({ kind: 'sticker' });
        await waitFor(() =>
            expect(renderPrint).toHaveBeenCalledTimes(
                CARD_STYLES.length + STICKER_STYLES.length,
            ),
        );
        expect(Object.keys(result.current.states)).toEqual([...STICKER_STYLES]);

        rerender({ kind: 'card' });
        expect(result.current.states.ticket?.print).not.toBeNull();
        expect(renderPrint).toHaveBeenCalledTimes(
            CARD_STYLES.length + STICKER_STYLES.length,
        );
    });
});
