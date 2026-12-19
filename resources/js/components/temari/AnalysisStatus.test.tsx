import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { describe, expect, it, onTestFinished, vi } from 'vitest';

import type { AnalysisPayload } from '@/types/inertia';

import * as analysisTrigger from '@/hooks/useAnalysisTrigger';
import {
    NARRATION_LINE_HEIGHT,
    setMockPage,
    stubNarrationLayout,
} from '@/test/setup';

import AnalysisStatus, { rendersNothing } from './AnalysisStatus';

vi.mock('@/hooks/useAnalysisTrigger', async (importActual) => {
    const actual =
        await importActual<typeof import('@/hooks/useAnalysisTrigger')>();

    return { ...actual, useAnalysisTrigger: vi.fn(actual.useAnalysisTrigger) };
});

const BADGE_TEXT = /calculated with old zones/;
const OLD_TS = '2026-01-01T00:00:00+00:00';
const NEW_TS = '2026-02-01T00:00:00+00:00';

function payload(overrides: Partial<AnalysisPayload> = {}): AnalysisPayload {
    return {
        id: null,
        status: 'pending',
        content: null,
        title: null,
        type: 'briefing_mascot_voice',
        is_zone_dependent: false,
        subject_type: 'briefing_user_day',
        subject_id: 1,
        discriminator: null,
        ...overrides,
    };
}

describe('AnalysisStatus', () => {
    it('hands the trigger hook the same reload list on every render', () => {
        const { rerender } = render(<AnalysisStatus analysis={payload()} />);
        rerender(<AnalysisStatus analysis={payload()} />);

        const lists = vi
            .mocked(analysisTrigger.useAnalysisTrigger)
            .mock.calls.map(([, reloadProps]) => reloadProps);
        expect(lists.length).toBeGreaterThan(1);
        expect(new Set(lists).size).toBe(1);
    });

    it('renders done content with the reanalyze button by default', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'done', content: 'Halo Temari' })}
            />,
        );
        expect(screen.getByText('Halo Temari')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /reread/ }),
        ).toBeInTheDocument();
    });

    it('renders a headline above the body when the payload has a title', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    title: 'a quiet week',
                    content: 'Four easy runs held the line.',
                })}
            />,
        );
        const headline = screen.getByText('a quiet week');
        expect(headline.tagName).toBe('H3');
        expect(headline).toHaveClass('font-serif', 'italic');
        expect(headline.parentElement?.textContent).toBe(
            'a quiet weekFour easy runs held the line.',
        );
    });

    it('renders the headline as a level-3 heading with its bold spans in strong', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    title: 'a **quiet** week',
                    content: 'Four easy runs held the line.',
                })}
            />,
        );
        const heading = screen.getByRole('heading', {
            level: 3,
            name: 'a quiet week',
        });
        expect(heading.textContent).toBe('a quiet week');
        expect(heading).toHaveClass('max-w-prose');
        expect(screen.getByText('quiet').tagName).toBe('STRONG');
    });

    describe('collapsible', () => {
        function renderStory(
            content: string,
            props: { collapsible?: boolean; title?: string | null } = {},
        ) {
            const { collapsible = true, title = 'a quiet week' } = props;

            return render(
                <AnalysisStatus
                    collapsible={collapsible}
                    analysis={payload({ status: 'done', title, content })}
                    renderContent={(text) => <p>{text}</p>}
                />,
            );
        }

        function clampBox(): HTMLElement {
            return screen.getByText(/One beat/).parentElement!
                .parentElement as HTMLElement;
        }

        it('clamps a body taller than four lines below its headline, and opens it on toggle', () => {
            stubNarrationLayout(200);
            renderStory('One beat.\n\nTwo beats.');

            const toggle = screen.getByRole('button', { name: 'read more' });
            expect(toggle).toHaveAttribute('aria-expanded', 'false');
            expect(
                document.getElementById(
                    toggle.getAttribute('aria-controls') as string,
                ),
            ).toContainElement(screen.getByText('a quiet week'));
            expect(clampBox()).not.toContainElement(
                screen.getByText('a quiet week'),
            );
            expect(clampBox().style.maxHeight).toBe(
                `${NARRATION_LINE_HEIGHT * 4 + 8}px`,
            );
            expect(clampBox().style.maskImage).toContain('linear-gradient');
            expect(clampBox()).toHaveClass(
                '-m-1',
                'p-1',
                'overflow-hidden',
                'motion-reduce:transition-none',
            );

            fireEvent.click(toggle);

            expect(clampBox().style.maxHeight).toBe('208px');
            expect(clampBox().style.maskImage).toBe('');
            expect(
                screen.getByRole('button', { name: 'show less' }),
            ).toHaveAttribute('aria-expanded', 'true');

            fireEvent.click(screen.getByRole('button', { name: 'show less' }));

            expect(clampBox().style.maxHeight).toBe(
                `${NARRATION_LINE_HEIGHT * 4 + 8}px`,
            );
        });

        it('opens a clamped body when focus lands inside it', () => {
            stubNarrationLayout(200);
            render(
                <AnalysisStatus
                    collapsible
                    analysis={payload({
                        status: 'done',
                        title: 'a quiet week',
                        content: 'One beat.',
                    })}
                    renderContent={(text) => (
                        <p>
                            {text} <a href="#session">the session</a>
                        </p>
                    )}
                />,
            );

            fireEvent.focus(screen.getByRole('link', { name: 'the session' }));

            expect(
                screen.getByRole('button', { name: 'show less' }),
            ).toHaveAttribute('aria-expanded', 'true');
        });

        it('clamps an untitled single-paragraph body too', () => {
            stubNarrationLayout(200);
            renderStory('One beat, long enough to run past four lines.', {
                title: null,
            });

            expect(
                screen.getByRole('button', { name: 'read more' }),
            ).toBeInTheDocument();
        });

        it('draws the toggle as a leaf-ink link leading the meta row, apart from reread', () => {
            stubNarrationLayout(200);
            render(
                <AnalysisStatus
                    collapsible
                    analysis={payload({
                        id: 7,
                        status: 'done',
                        title: 'a quiet week',
                        content: 'One beat.\n\nTwo beats.',
                    })}
                    renderContent={(text) => <p>{text}</p>}
                />,
            );

            const toggle = screen.getByRole('button', { name: 'read more' });
            const flag = screen.getByRole('button', { name: 'flag this read' });
            expect(toggle).toHaveClass('text-leaf-ink');
            expect(toggle).not.toHaveClass('rounded-full');
            expect(toggle.parentElement).toBe(
                flag.parentElement?.parentElement,
            );
            expect(
                screen.getByRole('button', { name: /reread/ }).parentElement,
            ).not.toBe(toggle.parentElement);
        });

        it('draws no toggle and no clamp when the body fits in four lines', () => {
            stubNarrationLayout(NARRATION_LINE_HEIGHT * 4);
            renderStory('One beat.\n\nTwo beats.');

            expect(
                screen.queryByRole('button', { name: /read more/ }),
            ).toBeNull();
            expect(clampBox().style.maxHeight).toBe('');
        });

        it('draws no toggle and no clamp when the surface has not opted in', () => {
            stubNarrationLayout(200);
            renderStory('One beat.\n\nTwo beats.', { collapsible: false });

            expect(
                screen.queryByRole('button', { name: /read more/ }),
            ).toBeNull();
            expect(clampBox().style.maxHeight).toBe('');
        });
    });

    describe('foldAfterSentences', () => {
        const CONTENT =
            'Keep it easy. Thursday is in the legs. Hold your pace.';

        function renderFolded(
            props: Partial<Parameters<typeof AnalysisStatus>[0]> = {},
            content = CONTENT,
        ) {
            vi.useFakeTimers();
            onTestFinished(() => {
                vi.useRealTimers();
            });
            vi.setSystemTime(new Date('2026-07-07T12:00:00Z'));

            return render(
                <AnalysisStatus
                    foldAfterSentences={1}
                    analysis={payload({
                        id: 7,
                        status: 'done',
                        title: 'a quiet week',
                        content,
                        generated_at: '2026-07-07T11:55:00.000Z',
                    })}
                    renderContent={(text) => <p data-testid="body">{text}</p>}
                    {...props}
                />,
            );
        }

        it('shows the headline and the first sentence, and opens the whole text in place', () => {
            renderFolded();

            expect(screen.getByTestId('body').textContent).toBe(
                'Keep it easy.',
            );
            expect(screen.getByText('a quiet week')).toBeInTheDocument();

            fireEvent.click(screen.getByRole('button', { name: 'read more' }));

            expect(screen.getByTestId('body').textContent).toBe(CONTENT);

            fireEvent.click(screen.getByRole('button', { name: 'show less' }));

            expect(screen.getByTestId('body').textContent).toBe(
                'Keep it easy.',
            );
        });

        it('keeps the toggle on the left of the generated stamp in one row, folded and open', () => {
            renderFolded();
            const stamp = () => screen.getByText(/generated 5 min ago/);
            const toggle = () =>
                screen.getByRole('button', { name: /read more|show less/ });

            expect(toggle().parentElement).toBe(
                stamp().parentElement?.parentElement,
            );
            expect(toggle().parentElement).toHaveClass('flex', 'items-center');
            expect(
                toggle().compareDocumentPosition(stamp()) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ).toBeTruthy();

            fireEvent.click(toggle());

            expect(toggle()).toHaveTextContent('show less');
            expect(toggle().parentElement).toBe(
                stamp().parentElement?.parentElement,
            );
        });

        it('draws no toggle when the text fits within the fold', () => {
            renderFolded({}, 'Keep it easy.');

            expect(screen.getByTestId('body').textContent).toBe(
                'Keep it easy.',
            );
            expect(
                screen.queryByRole('button', { name: 'read more' }),
            ).toBeNull();
        });

        it('draws the details under the meta row, outside the fold', () => {
            renderFolded({
                renderDetails: () => <p data-testid="details">claims</p>,
            });

            const toggle = screen.getByRole('button', { name: 'read more' });
            const details = screen.getByTestId('details');

            expect(
                toggle.compareDocumentPosition(details) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ).toBeTruthy();
            fireEvent.click(toggle);
            expect(screen.getByTestId('details')).toBeInTheDocument();
        });

        it('draws no details while the block is not done', () => {
            render(
                <AnalysisStatus
                    analysis={payload({ status: 'pending' })}
                    renderDetails={() => <p data-testid="details">claims</p>}
                />,
            );

            expect(screen.queryByTestId('details')).toBeNull();
        });
    });

    it('renders only the body when the payload has no title', () => {
        const { container } = render(
            <AnalysisStatus
                analysis={payload({ status: 'done', content: 'Halo Temari' })}
            />,
        );
        expect(screen.getByText('Halo Temari')).toBeInTheDocument();
        expect(container.querySelector('p.font-serif')).toBeNull();
    });

    it('hides the reanalyze button when allowReanalyze is false', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'done', content: 'Halo' })}
                allowReanalyze={false}
            />,
        );
        expect(
            screen.queryByRole('button', { name: /reread/ }),
        ).not.toBeInTheDocument();
    });

    it('uses renderContent for custom rendering when provided', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'done', content: 'raw' })}
                renderContent={(content) => (
                    <span data-testid="custom">[{content}]</span>
                )}
            />,
        );
        expect(screen.getByTestId('custom').textContent).toBe('[raw]');
    });

    it('shows Temari thinking beside the skeleton only when the caller asks', () => {
        const { container, rerender } = render(
            <AnalysisStatus analysis={payload({ status: 'queued' })} />,
        );
        expect(container.querySelector('svg[data-mascot]')).toBeNull();

        rerender(
            <AnalysisStatus
                analysis={payload({ status: 'queued' })}
                thinkingMark
            />,
        );
        expect(container.querySelector('svg[data-mascot]')).toHaveAttribute(
            'data-mascot',
            'thinking',
        );
        expect(container.querySelector('svg[data-mascot]')).toHaveAttribute(
            'width',
            '40',
        );

        rerender(
            <AnalysisStatus
                analysis={payload({ status: 'done' })}
                thinkingMark
            />,
        );
        expect(container.querySelector('svg[data-mascot]')).toBeNull();
    });

    it('renders a skeleton placeholder when queued', () => {
        const { container } = render(
            <AnalysisStatus analysis={payload({ status: 'queued' })} />,
        );
        expect(screen.getByRole('status')).toBeInTheDocument();
        expect(container.querySelector('.skeleton')).not.toBeNull();
    });

    it('renders a skeleton placeholder when processing', () => {
        const { container } = render(
            <AnalysisStatus analysis={payload({ status: 'processing' })} />,
        );
        expect(screen.getByRole('status')).toBeInTheDocument();
        expect(container.querySelector('.skeleton')).not.toBeNull();
    });

    it('flips the queued skeleton to a quiet "check back later" state after polling gives up', async () => {
        vi.useFakeTimers();
        try {
            render(
                <AnalysisStatus
                    analysis={payload({ status: 'queued' })}
                    inertiaReloadProps={['briefing']}
                />,
            );
            // The working skeleton shows while polling is live.
            expect(screen.getByRole('status')).toBeInTheDocument();

            // Poll past the 30-attempt cap; the slot retires and notifies.
            // eslint-disable-next-line @typescript-eslint/require-await -- async act flushes the effects and promises the callback queues
            await act(async () => {
                vi.advanceTimersByTime(20 * 60 * 1000);
            });

            expect(
                screen.getByText(/still processing, check back in a bit/),
            ).toBeInTheDocument();
            expect(screen.queryByRole('status')).toBeNull();
        } finally {
            vi.useRealTimers();
        }
    });

    it('renders the failed retry button', () => {
        render(<AnalysisStatus analysis={payload({ status: 'failed' })} />);
        expect(
            screen.getByRole('button', { name: /try again/ }),
        ).toBeInTheDocument();
    });

    it('renders nothing when status is pending with no content', () => {
        const { container } = render(
            <AnalysisStatus analysis={payload({ status: 'pending' })} />,
        );
        expect(container).toBeEmptyDOMElement();
    });

    it('shows the "not available yet" note and no trigger when awaitingSchedule (current week)', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'pending' })}
                awaitingSchedule
            />,
        );
        expect(
            screen.getByText(/this week's recap isn't available yet/),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /Ask Temari to read it/ }),
        ).not.toBeInTheDocument();
    });

    // A queued row would otherwise draw the "thinking it over" skeleton, which
    // says nothing about why this particular block has never had text.
    it('keeps the note instead of the skeleton while a queued block awaits its reason', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'queued' })}
                awaitingSchedule
                awaitingScheduleLabel="temari is reading your first week\u2026"
            />,
        );
        expect(
            screen.getByText(/temari is reading your first week/),
        ).toBeInTheDocument();
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('uses a custom awaitingScheduleLabel when provided (e.g. the current month)', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'pending' })}
                awaitingSchedule
                awaitingScheduleLabel="This month's recap isn't available yet."
            />,
        );
        expect(
            screen.getByText(/This month's recap isn't available yet/),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /Ask Temari to read it/ }),
        ).not.toBeInTheDocument();
    });

    it('suppresses the reanalyze button on done content when awaitingSchedule', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'done', content: 'Halo' })}
                awaitingSchedule
            />,
        );
        expect(screen.getByText('Halo')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /reread/ }),
        ).not.toBeInTheDocument();
    });

    it('shows "Generated X ago" hint when generated_at is present on done content', () => {
        vi.useFakeTimers();
        const now = new Date('2026-07-07T12:00:00Z');
        vi.setSystemTime(now);
        const ts = new Date(now.getTime() - 5 * 60 * 1000).toISOString();
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    content: 'ok',
                    generated_at: ts,
                })}
            />,
        );
        expect(screen.getByText(/generated 5 min ago/)).toBeInTheDocument();
        vi.useRealTimers();
    });

    it('shows attempt count when attempts > 1 on queued/processing', () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'processing', attempts: 3 })}
            />,
        );
        expect(screen.getByText(/attempt 3/)).toBeInTheDocument();
    });

    it('disables reread and shows countdown when retry_after_seconds > 0', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    content: 'x',
                    retry_after_seconds: 125,
                })}
            />,
        );
        const button = screen.getByRole('button', { name: /Wait 2:05/ });
        expect(button).toBeDisabled();
    });

    it("draws the trigger as the prototype's right-aligned muted pill", () => {
        render(
            <AnalysisStatus
                analysis={payload({ status: 'done', content: 'x' })}
            />,
        );
        const button = screen.getByRole('button', { name: /^reread$/ });
        expect(button).toHaveClass(
            'self-end',
            'rounded-full',
            'bg-muted',
            'text-label-micro',
        );
    });

    it('reads the cooldown as "next in", matching Plan\'s own replan trigger', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    content: 'x',
                    retry_after_seconds: 125,
                })}
            />,
        );
        expect(screen.getByText('next in 2:05')).toBeInTheDocument();
    });

    it('decrements the cooldown countdown each second', async () => {
        vi.useFakeTimers();
        try {
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'x',
                        retry_after_seconds: 4,
                    })}
                />,
            );

            expect(
                screen.getByRole('button', { name: /Wait 0:04/ }),
            ).toBeInTheDocument();

            // eslint-disable-next-line @typescript-eslint/require-await -- async act flushes the effects and promises the callback queues
            await act(async () => {
                vi.advanceTimersByTime(1000);
            });
            expect(
                screen.getByRole('button', { name: /Wait 0:03/ }),
            ).toBeInTheDocument();

            // eslint-disable-next-line @typescript-eslint/require-await -- async act flushes the effects and promises the callback queues
            await act(async () => {
                vi.advanceTimersByTime(4000);
            });
            // Countdown reaches 0 → button re-enables to "reread".
            expect(
                screen.getByRole('button', { name: /^reread$/ }),
            ).not.toBeDisabled();
        } finally {
            vi.useRealTimers();
        }
    });

    it('renders the rate-limited note after a 429 response', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: false,
            status: 429,
            json: () => Promise.resolve({}),
        });
        const original = globalThis.fetch;
        globalThis.fetch = fetchMock;
        document.head.innerHTML = '<meta name="csrf-token" content="t" />';

        try {
            render(
                <AnalysisStatus
                    analysis={payload({ status: 'done', content: 'x' })}
                />,
            );

            // eslint-disable-next-line @typescript-eslint/require-await -- async act flushes the effects and promises the callback queues
            await act(async () => {
                fireEvent.click(screen.getByRole('button', { name: /reread/ }));
            });

            await waitFor(() => {
                expect(
                    screen.getByText(/easy there, temari's overwhelmed/),
                ).toBeInTheDocument();
            });
        } finally {
            globalThis.fetch = original;
            document.head.innerHTML = '';
        }
    });

    it('respects the sm size class on done content', () => {
        const { container } = render(
            <AnalysisStatus
                analysis={payload({ status: 'done', content: 'mini' })}
                size="sm"
            />,
        );
        const body = container.querySelector('div.text-sm');
        expect(body).not.toBeNull();
    });

    describe('when AI is globally paused', () => {
        it('hides the "reread" button on done content but keeps the content', () => {
            setMockPage({ aiPaused: true });
            render(
                <AnalysisStatus
                    analysis={payload({ status: 'done', content: 'Halo' })}
                />,
            );
            expect(screen.getByText('Halo')).toBeInTheDocument();
            expect(
                screen.queryByRole('button', { name: /reread/ }),
            ).not.toBeInTheDocument();
        });

        it('hides the "try again" button on a failed block', () => {
            setMockPage({ aiPaused: true });
            render(<AnalysisStatus analysis={payload({ status: 'failed' })} />);
            expect(
                screen.queryByRole('button', { name: /try again/ }),
            ).not.toBeInTheDocument();
        });

        it('says a failed block will be written once Temari is back, not to try again', () => {
            setMockPage({ aiPaused: true, aiPauseRetriesFailed: true });
            render(<AnalysisStatus analysis={payload({ status: 'failed' })} />);
            expect(
                screen.getByText('this will be written once temari is back.'),
            ).toBeInTheDocument();
            expect(screen.queryByText(/try again/i)).not.toBeInTheDocument();
        });

        it('makes no written-on-return promise under a pause that does not retry failed blocks', () => {
            setMockPage({ aiPaused: true, aiPauseRetriesFailed: false });
            render(<AnalysisStatus analysis={payload({ status: 'failed' })} />);
            expect(
                screen.queryByText('this will be written once temari is back.'),
            ).not.toBeInTheDocument();
        });

        it('hides the empty-state trigger on a pending block', () => {
            setMockPage({ aiPaused: true });
            render(
                <AnalysisStatus analysis={payload({ status: 'pending' })} />,
            );
            expect(
                screen.queryByRole('button', { name: /Ask Temari to read it/ }),
            ).not.toBeInTheDocument();
        });
    });

    describe('chained behavior', () => {
        it('shows "reread" on a done block when it is the chain head', () => {
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'recap',
                        type: 'weekly_recap',
                    })}
                    chained
                    isChainHead
                />,
            );
            expect(
                screen.getByRole('button', { name: /reread/ }),
            ).toBeInTheDocument();
        });

        it('hides "reread" on a done block that is not the chain head', () => {
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'recap',
                        type: 'weekly_recap',
                    })}
                    chained
                    isChainHead={false}
                />,
            );
            expect(screen.getByText('recap')).toBeInTheDocument();
            expect(
                screen.queryByRole('button', { name: /reread/ }),
            ).not.toBeInTheDocument();
        });

        it('still shows "try again" on a failed chained block (resumes the chain) even when not head', () => {
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'failed',
                        type: 'weekly_recap',
                    })}
                    chained
                    isChainHead={false}
                />,
            );
            expect(
                screen.getByRole('button', { name: /try again/ }),
            ).toBeInTheDocument();
        });

        it('renders nothing on a pending chained block even when not head', () => {
            const { container } = render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'pending',
                        type: 'weekly_recap',
                    })}
                    chained
                    isChainHead={false}
                />,
            );
            expect(container).toBeEmptyDOMElement();
        });

        it('standalone (non-chained) done block keeps "reread" regardless of isChainHead', () => {
            render(
                <AnalysisStatus
                    analysis={payload({ status: 'done', content: 'x' })}
                    isChainHead={false}
                />,
            );
            expect(
                screen.getByRole('button', { name: /reread/ }),
            ).toBeInTheDocument();
        });
    });

    describe('stale-zones badge', () => {
        it('shows on a zone-dependent block generated before the zones changed', () => {
            setMockPage({ hrZonesChangedAt: NEW_TS });
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'zone',
                        is_zone_dependent: true,
                        generated_at: OLD_TS,
                    })}
                />,
            );
            expect(screen.getByText(BADGE_TEXT)).toBeInTheDocument();
        });

        it('hides when the block was generated after the zones changed', () => {
            setMockPage({ hrZonesChangedAt: OLD_TS });
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'zone',
                        is_zone_dependent: true,
                        generated_at: NEW_TS,
                    })}
                />,
            );
            expect(screen.queryByText(BADGE_TEXT)).not.toBeInTheDocument();
        });

        it('hides for zone-agnostic analysis types even when stale', () => {
            setMockPage({ hrZonesChangedAt: NEW_TS });
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'pidato',
                        is_zone_dependent: false,
                        generated_at: OLD_TS,
                    })}
                />,
            );
            expect(screen.queryByText(BADGE_TEXT)).not.toBeInTheDocument();
        });

        it('hides when hrZonesChangedAt is null', () => {
            setMockPage({ hrZonesChangedAt: null });
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'zone',
                        is_zone_dependent: true,
                        generated_at: OLD_TS,
                    })}
                />,
            );
            expect(screen.queryByText(BADGE_TEXT)).not.toBeInTheDocument();
        });

        it('shows for any zone-dependent block regardless of its type', () => {
            setMockPage({ hrZonesChangedAt: NEW_TS });
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'x',
                        type: 'weekly_recap',
                        is_zone_dependent: true,
                        generated_at: OLD_TS,
                    })}
                />,
            );
            expect(screen.getByText(BADGE_TEXT)).toBeInTheDocument();
        });
    });

    it('keeps stale plan narration visible and labels it as earlier-plan context', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    content: 'the old read remains useful context.',
                    is_stale: true,
                    stale_at: NEW_TS,
                })}
            />,
        );

        expect(
            screen.getByText('the old read remains useful context.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('based on an earlier plan'),
        ).toBeInTheDocument();
    });

    it('draws the flag at the end of the "generated" meta line', () => {
        vi.useFakeTimers();
        const now = new Date('2026-07-07T12:00:00Z');
        vi.setSystemTime(now);
        render(
            <AnalysisStatus
                analysis={payload({
                    id: 7,
                    status: 'done',
                    content: 'Halo',
                    generated_at: new Date(
                        now.getTime() - 5 * 60 * 1000,
                    ).toISOString(),
                })}
            />,
        );

        const flag = screen.getByRole('button', { name: 'flag this read' });

        expect(flag).toHaveTextContent('');
        expect(screen.getByText(/generated 5 min ago/).parentElement).toBe(
            flag.parentElement,
        );
        expect(
            screen.getByRole('button', { name: /reread/ }).parentElement,
        ).not.toBe(flag.parentElement);
        vi.useRealTimers();
    });

    it('right-aligns the meta line when no read-more toggle leads it', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    id: 7,
                    status: 'done',
                    content: 'Halo',
                    generated_at: new Date().toISOString(),
                })}
            />,
        );

        expect(screen.getByText(/generated/).parentElement).toHaveClass(
            'ml-auto',
        );
    });

    it('right-aligns the flag on its own when the block has no timestamp', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    id: 7,
                    status: 'done',
                    content: 'Halo',
                    generated_at: null,
                })}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'flag this read' })
                .parentElement,
        ).toHaveClass('ml-auto');
    });

    it('draws reread as the filled pill below the block', () => {
        render(
            <AnalysisStatus
                analysis={payload({ id: 7, status: 'done', content: 'Halo' })}
            />,
        );

        expect(screen.getByRole('button', { name: 'reread' })).toHaveClass(
            'bg-muted',
        );
    });

    it('highlights reread with a horizon ring and an accessible description when the block was filled while the athlete was away', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    content: 'Halo',
                    unread_while_away: true,
                })}
            />,
        );

        const button = screen.getByRole('button', { name: /reread/ });
        expect(button.className).toContain('ring-[1.5px]');
        expect(button.className).toContain('ring-horizon/45');

        const description = screen.getByText("temari hasn't read this one yet");
        expect(description).toHaveClass('sr-only');
        expect(button.getAttribute('aria-describedby')).toBe(description.id);
    });

    it.each([
        ['a demo fill', {}],
        ['a cost-ceiling degrade', {}],
        ['a too-old backfill fill', {}],
        ['a pre-connect fill', {}],
    ])(
        'shows no ring or description on reread for %s (unread_while_away not set)',
        (_label, overrides) => {
            render(
                <AnalysisStatus
                    analysis={payload({
                        status: 'done',
                        content: 'Halo',
                        ...overrides,
                    })}
                />,
            );

            const button = screen.getByRole('button', { name: /reread/ });
            expect(button.className).not.toContain('ring-horizon');
            expect(button.getAttribute('aria-describedby')).toBeNull();
        },
    );

    it('shows no ring or description on reread once unread_while_away is explicitly false', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    status: 'done',
                    content: 'Halo',
                    unread_while_away: false,
                })}
            />,
        );

        const button = screen.getByRole('button', { name: /reread/ });
        expect(button.className).not.toContain('ring-horizon');
        expect(button.getAttribute('aria-describedby')).toBeNull();
    });

    it('draws no flag at all on a read already flagged', () => {
        render(
            <AnalysisStatus
                analysis={payload({
                    id: 7,
                    status: 'done',
                    content: 'Halo',
                    flagged: true,
                })}
            />,
        );

        expect(screen.queryByLabelText('flagged')).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'flag this read' }),
        ).toBeNull();
    });

    it('draws the flag even when the block cannot be reread', () => {
        render(
            <AnalysisStatus
                allowReanalyze={false}
                analysis={payload({ id: 7, status: 'done', content: 'Halo' })}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'flag this read' }),
        ).toBeInTheDocument();
    });
});

describe('rendersNothing', () => {
    it('is true for a plain pending block and false when window-gated', () => {
        expect(rendersNothing('pending', null)).toBe(true);
        expect(rendersNothing('pending', null, true)).toBe(false);
    });

    it('is false for queued, processing, failed and done-with-content', () => {
        expect(rendersNothing('queued', null)).toBe(false);
        expect(rendersNothing('processing', null)).toBe(false);
        expect(rendersNothing('failed', null)).toBe(false);
        expect(rendersNothing('done', 'text')).toBe(false);
    });

    it('agrees with the component for a pending block', () => {
        const { container } = render(
            <AnalysisStatus analysis={payload({ status: 'pending' })} />,
        );
        expect(container).toBeEmptyDOMElement();
    });
});
