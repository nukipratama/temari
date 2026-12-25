import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import type { AnalysisPayload } from '@/types/inertia';

import { setMockPage } from '@/test/setup';

import TrendsHero from './TrendsHero';

const TREND = Array.from({ length: 30 }, (_, i) => ({
    date: `2026-01-${String(i + 1).padStart(2, '0')}`,
    ctl: 40 + i,
    atl: 30,
    form_status: 'fresh' as const,
}));

function payload(overrides: Partial<AnalysisPayload> = {}): AnalysisPayload {
    return {
        id: null,
        status: 'pending',
        content: null,
        title: null,
        type: 'trend_read',
        is_zone_dependent: true,
        subject_type: 'trend_read_user_range',
        subject_id: 1,
        discriminator: 'arc',
        ...overrides,
    };
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('TrendsHero', () => {
    it('speaks the title of a read, with the story, paragraphs and bold kept, behind read more', () => {
        render(
            <TrendsHero
                trend={TREND}
                analysis={payload({
                    status: 'done',
                    title: 'eight weeks out, and the target is a stretch.',
                    content:
                        'The supported time came down.\n\nThe **long run** carried it.',
                })}
            />,
        );

        expect(
            screen.getByText('eight weeks out, and the target is a stretch.'),
        ).toHaveClass('type-voice');
        expect(
            screen.queryByText(/The supported time came down/),
        ).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));

        const story = screen.getByText(/The supported time came down/);
        expect(story).toHaveClass('narration');
        expect(story.querySelectorAll('[data-paragraph-gap]')).toHaveLength(1);
        expect(screen.getByText('long run').tagName).toBe('STRONG');
        expect(
            screen.getAllByText(
                'eight weeks out, and the target is a stretch.',
            ),
        ).toHaveLength(1);

        fireEvent.click(screen.getByRole('button', { name: 'show less' }));
        expect(
            screen.queryByText(/The supported time came down/),
        ).not.toBeInTheDocument();
    });

    it('splits an untitled read on its first blank line', () => {
        render(
            <TrendsHero
                trend={TREND}
                analysis={payload({
                    status: 'done',
                    content: 'load is climbing.\n\nIt moved from 40 to 55.',
                })}
            />,
        );

        expect(screen.getByText('load is climbing.')).toHaveClass('type-voice');
        fireEvent.click(screen.getByRole('button', { name: 'read more' }));
        expect(screen.getByText('It moved from 40 to 55.')).toBeInTheDocument();
    });

    it('offers no read more when the read is one line', () => {
        render(
            <TrendsHero
                trend={TREND}
                analysis={payload({ status: 'done', content: 'just a line.' })}
            />,
        );

        expect(screen.getByText('just a line.')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'read more' }),
        ).not.toBeInTheDocument();
    });

    it.each(['pending', 'failed'] as const)(
        'keeps the figure and offers a retry when the read is %s',
        (status) => {
            render(<TrendsHero trend={TREND} analysis={payload({ status })} />);

            expect(screen.getByText('69')).toBeInTheDocument();
            expect(screen.getByText(/not written yet/)).toBeInTheDocument();
            expect(
                screen.getByRole('button', { name: 'try again' }),
            ).toBeInTheDocument();
        },
    );

    it.each(['queued', 'processing'] as const)(
        'says the read is being written, with nothing to press, while it is %s',
        (status) => {
            render(<TrendsHero trend={TREND} analysis={payload({ status })} />);

            expect(screen.getByText(/thinking it over/)).toBeInTheDocument();
            expect(
                screen.queryByRole('button', { name: 'try again' }),
            ).not.toBeInTheDocument();
        },
    );

    it('offers no retry while narration is paused', () => {
        setMockPage({ aiPaused: true });
        render(<TrendsHero trend={TREND} analysis={payload()} />);

        expect(screen.getByText(/not written yet/)).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'try again' }),
        ).not.toBeInTheDocument();
    });

    it('posts the trigger once on try again', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: () => Promise.resolve(payload({ status: 'queued' })),
        });
        vi.stubGlobal('fetch', fetchMock);
        document.head.innerHTML = '<meta name="csrf-token" content="t" />';
        render(
            <TrendsHero
                trend={TREND}
                analysis={payload({ status: 'failed' })}
            />,
        );

        // eslint-disable-next-line @typescript-eslint/require-await -- async act flushes the effects and promises the callback queues
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'try again' }));
        });

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('keeps the read when there is no load history to draw', () => {
        render(
            <TrendsHero
                trend={[]}
                analysis={payload({ status: 'done', content: 'early days.' })}
            />,
        );

        expect(screen.getByText('early days.')).toBeInTheDocument();
        expect(
            screen.getByText(/not enough training history yet/),
        ).toBeInTheDocument();
    });
});
