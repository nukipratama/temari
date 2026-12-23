import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { AnalysisPayload, BriefingResult } from '@/types/inertia';

import { showToast } from '@/hooks/useToast';
import { makeUser, setMockPage } from '@/test/setup';
import {
    makeDay,
    makeRestDay,
    makeTempoDay,
    makeWeekPlan,
    TODAY,
    weekSnapshot,
} from '@/test/weekPlan';

import TodaySession from './TodaySession';

vi.mock('@/hooks/useToast', () => ({ showToast: vi.fn() }));

function briefing(
    content: string | null,
    voice: Partial<AnalysisPayload> = {},
): BriefingResult {
    return {
        firstRead: false,
        mascotVoice: {
            id: 4,
            status: 'done',
            content,
            title: null,
            type: 'briefing_mascot_voice',
            subject_type: 'briefing_user_day',
            subject_id: 1,
            discriminator: TODAY,
            ...voice,
        },
        mood: 'blazing',
    };
}

const EASY = briefing('Easy 6k.');

const openRead = () =>
    fireEvent.click(screen.getByRole('button', { name: 'read more' }));

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
        today: TODAY,
    });
});

describe('TodaySession', () => {
    describe("Temari's line", () => {
        it('speaks the title of a headlined briefing and keeps its story behind read more', () => {
            render(
                <TodaySession
                    briefing={briefing(
                        'Thursday is still in the legs.\n\nHold your normal pace.',
                        { title: 'easy 30 today.' },
                    )}
                    weekPlan={makeWeekPlan()}
                />,
            );

            expect(screen.getByText('easy 30 today.')).toHaveClass(
                'type-voice',
            );
            expect(screen.queryByText(/still in the legs/)).toBeNull();

            openRead();

            expect(
                screen.getByText(/Thursday is still in the legs\./),
            ).toBeInTheDocument();
            expect(
                screen.getByText(/Hold your normal pace\./),
            ).toBeInTheDocument();

            fireEvent.click(screen.getByRole('button', { name: 'show less' }));
            expect(screen.queryByText(/still in the legs/)).toBeNull();
        });

        it('speaks the opening sentence of a plain briefing, without splitting a decimal', () => {
            render(
                <TodaySession
                    briefing={briefing('You ran 25.5 km. Take it easy today.')}
                    weekPlan={makeWeekPlan()}
                />,
            );

            expect(screen.getByText('You ran 25.5 km.')).toHaveClass(
                'type-voice',
            );
            openRead();
            expect(screen.getByText('Take it easy today.')).toBeInTheDocument();
        });

        it('drops the quote marks around a quoted line', () => {
            render(
                <TodaySession
                    briefing={briefing('“Just an easy one.”')}
                    weekPlan={makeWeekPlan()}
                />,
            );

            expect(screen.getByText('Just an easy one.')).toBeInTheDocument();
        });

        it('offers no read more when the hero already said everything', () => {
            render(<TodaySession briefing={EASY} weekPlan={makeWeekPlan()} />);

            expect(screen.queryByRole('button')).toBeNull();
        });

        it("links the read's citation to the session it points at", () => {
            const { container } = render(
                <TodaySession
                    briefing={briefing(
                        'So I am keeping this to [an easy run](session:today).',
                        { title: 'a hook.' },
                    )}
                    weekPlan={makeWeekPlan()}
                />,
            );
            openRead();

            expect(
                screen.getByRole('button', { name: /show .* on this page/i }),
            ).toHaveTextContent('an easy run');
            expect(
                container.querySelector('#anchor-session-today'),
            ).toBeInTheDocument();
        });

        it('shows a citation in the spoken line as plain words', () => {
            render(
                <TodaySession
                    briefing={briefing('Keep to [an easy run](session:today).')}
                    weekPlan={makeWeekPlan()}
                />,
            );

            expect(
                screen.getByText('Keep to an easy run.'),
            ).toBeInTheDocument();
        });

        it.each([
            ['queued', {}, "temari's thinking it over…"],
            ['processing', {}, "temari's thinking it over…"],
            ['failed', {}, 'temari is taking a moment. try again shortly.'],
            [
                'failed',
                { aiPaused: true, aiPauseRetriesFailed: true },
                'this will be written once temari is back.',
            ],
        ] as const)('says where a %s read stands %o', (status, page, line) => {
            setMockPage({ auth: { user: makeUser() }, today: TODAY, ...page });
            render(
                <TodaySession
                    briefing={briefing(null, { status })}
                    weekPlan={makeWeekPlan()}
                />,
            );

            expect(screen.getByText(line)).toHaveClass('type-voice');
        });

        it('says it is reading while the very first briefing is written', () => {
            render(
                <TodaySession
                    briefing={{
                        ...briefing(null, { status: 'queued' }),
                        firstRead: true,
                    }}
                    weekPlan={makeWeekPlan()}
                />,
            );

            expect(
                screen.getByText('temari is reading your first week…'),
            ).toBeInTheDocument();
        });

        it('says so when the very first briefing fails', () => {
            render(
                <TodaySession
                    briefing={{
                        ...briefing(null, { status: 'failed' }),
                        firstRead: true,
                    }}
                    weekPlan={makeWeekPlan()}
                />,
            );

            expect(
                screen.getByText(
                    'temari is taking a moment. try again shortly.',
                ),
            ).toBeInTheDocument();
        });

        it.each([
            ['pending', null],
            ['done', '\n\n   \n\n'],
        ] as const)(
            'stays silent on a %s read with no words',
            (status, text) => {
                const { container } = render(
                    <TodaySession
                        briefing={briefing(text, { status })}
                        weekPlan={makeWeekPlan()}
                    />,
                );

                expect(container.querySelector('.type-voice')).toBeNull();
                expect(screen.getByText('8.0')).toBeInTheDocument();
            },
        );
    });

    it('opens the session detail the hero leaves out', () => {
        render(
            <TodaySession
                briefing={EASY}
                weekPlan={makeWeekPlan(makeTempoDay())}
                intervalsIcu="sent"
            />,
        );
        expect(screen.queryByText(/15 min warm-up/)).toBeNull();

        openRead();

        expect(
            screen.getByText('15 min warm-up → 20 min (~4 km) at 5:00/km'),
        ).toBeInTheDocument();
        expect(screen.getByText('sent to intervals.icu.')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'show less' }),
        ).toHaveAttribute(
            'aria-controls',
            screen.getByText('sent to intervals.icu.').closest('[id]')?.id,
        );
    });

    it('opens what rest does for the next easy run on a rest day', () => {
        render(
            <TodaySession
                briefing={EASY}
                weekPlan={makeWeekPlan(makeRestDay())}
                restDayEasePace={{ deltaSecPerKm: 12, direction: 'quicker' }}
            />,
        );
        openRead();

        expect(
            screen.getByText(
                'your easy runs after a rest day go 0:12/km quicker.',
            ),
        ).toBeInTheDocument();
    });

    it('keeps the weather and the hard-minute warning in the open', () => {
        render(
            <TodaySession
                briefing={EASY}
                weekPlan={makeWeekPlan(
                    {},
                    {
                        hard_budget: {
                            cap_minutes: 60,
                            spent_minutes: 51,
                            booked_minutes: 0,
                            left_minutes: 9,
                        },
                    },
                )}
                weatherLine={{ kind: 'rain', line: 'rain likely at 6 am' }}
            />,
        );

        expect(screen.getByText('rain likely at 6 am')).toBeInTheDocument();
        expect(
            screen.getByText('9 hard min left this week, so today stays easy.'),
        ).toBeInTheDocument();
    });

    it("offers to move yesterday's missed session", () => {
        render(
            <TodaySession
                briefing={EASY}
                weekPlan={makeWeekPlan({}, { missed_yesterday: '2026-01-06' })}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'missed: easy, 8.0 km move it' }),
        ).toHaveAttribute('href', '/plan?day=2026-01-06');
    });

    it('sends a runner without a plan to set one up, with the read a tap away', () => {
        render(
            <TodaySession
                briefing={briefing('You ran 16 km. Rest up.', {
                    title: 'a good week.',
                })}
                snapshot={weekSnapshot}
            />,
        );

        expect(
            screen.getByText("set one up and i'll lay out the weeks ahead."),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'set up a plan' }),
        ).toHaveAttribute('href', '/plan');
        expect(screen.queryByText('a good week.')).toBeNull();

        openRead();
        expect(screen.getByText('a good week.')).toBeInTheDocument();
    });

    describe('on a skipped day', () => {
        const skipped = makeWeekPlan({ id: 31, skipped: true });

        it('swaps the read and the notes for the skip and its restore', () => {
            render(
                <TodaySession
                    briefing={briefing('Easy run, 2.6 km. Keep it chatty.')}
                    weekPlan={skipped}
                    weatherLine={{ kind: 'rain', line: 'rain likely at 6 am' }}
                />,
            );

            expect(
                screen.getByText(
                    "skipped today. it won't be scored or count against your week.",
                ),
            ).toBeInTheDocument();
            expect(screen.queryByText(/Easy run/)).toBeNull();
            expect(screen.queryByText(/rain likely/)).toBeNull();
            expect(screen.getAllByRole('button')).toHaveLength(1);
        });

        it('restores through the plan session edit, holding the button while it sends', () => {
            vi.mocked(router.patch).mockImplementationOnce(
                (_url, _data, options) => {
                    options?.onStart?.({} as never);
                },
            );
            render(<TodaySession briefing={EASY} weekPlan={skipped} />);

            fireEvent.click(screen.getByRole('button', { name: 'restore' }));

            expect(
                vi.mocked(router.patch).mock.calls.at(-1)?.slice(0, 2),
            ).toEqual(['/plan/sessions/31', { skipped: false, pinned: false }]);
            expect(
                screen.getByRole('button', { name: 'restore' }),
            ).toBeDisabled();
        });

        it.each([
            ['onSuccess', null, ['restored']],
            ['onSuccess', 'The plan is updating right now.', []],
            ['onError', null, []],
        ] as const)(
            'toasts the restore only once it lands (%s, info %s)',
            (outcome, info, toasts) => {
                vi.mocked(showToast).mockClear();
                vi.mocked(router.patch).mockImplementationOnce(
                    (_url, _data, options) => {
                        options?.[outcome]?.({
                            props: {
                                flash: { success: null, error: null, info },
                            },
                        } as never);
                    },
                );
                render(<TodaySession briefing={EASY} weekPlan={skipped} />);

                fireEvent.click(
                    screen.getByRole('button', { name: 'restore' }),
                );

                expect(vi.mocked(showToast).mock.calls).toEqual(
                    toasts.map((message) => [message]),
                );
            },
        );
    });

    it('draws no notes card when the plan has nothing for today', () => {
        const { container } = render(
            <TodaySession
                briefing={EASY}
                weekPlan={makeWeekPlan(
                    {},
                    { days: [makeDay({ date: '2026-01-05' })] },
                )}
                snapshot={weekSnapshot}
            />,
        );

        expect(screen.getByText('nothing planned today')).toBeInTheDocument();
        expect(container.querySelector('[data-slot="card"]')).toBeNull();
    });
});
