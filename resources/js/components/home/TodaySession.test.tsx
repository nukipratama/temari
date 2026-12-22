import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { BriefingResult, WeekPlanDay } from '@/types/inertia';

import { showToast } from '@/hooks/useToast';
import { makeUser, setMockPage } from '@/test/setup';

import TodaySession from './TodaySession';

vi.mock('@/hooks/useToast', () => ({ showToast: vi.fn() }));

function briefing(
    content: string,
    status = 'done',
    title: string | null = null,
): BriefingResult {
    return {
        firstRead: false,
        mascotVoice: {
            id: 4,
            status: status as BriefingResult['mascotVoice']['status'],
            content,
            title,
            type: 'briefing_mascot_voice',
            subject_type: 'briefing_user_day',
            subject_id: 1,
            discriminator: '2026-06-12',
        },
        mood: 'blazing',
    };
}

function day(overrides: Partial<WeekPlanDay> = {}): WeekPlanDay {
    return {
        id: 1,
        date: '2026-06-12',
        phase: 'build',
        session_type: 'easy',
        segments: [
            {
                key: 'main',
                minutes: 48,
                zone: 'Z2',
                pace_label: 'easy',
                km: 5.2,
                pace_sec_per_km: 360,
            },
        ],
        distance_km: 8,
        asked_km: 8,
        pinned: false,
        skipped: false,
        status: 'planned',
        compliance_score: null,
        ran_anyway: false,
        prescribed_km: null,
        prescription_why: null,
        budget_change: null,
        fall_off_tilt: null,
        goal_pace: null,
        stepping_stone: false,
        closes_at_goal_pace: false,
        fast_finish: null,
        race_long: null,
        time_trial: null,
        pacing: null,
        purpose: null,
        hr_cap_bpm: null,
        advice_note: null,
        eased_from: null,
        pace_eased_from: null,
        dropped_from: null,
        hard_day_why: null,
        credit_note: null,
        ran_hot: false,
        result_note: null,
        ran_pace_sec_per_km: null,
        ran_label: null,
        actual_km: null,
        credited_km: null,
        activities: [],
        override: null,
        ...overrides,
    };
}

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
    });
});

function expectSession(km: string, line: string) {
    expect(
        screen.getByText(km, { selector: '.text-stat' }),
    ).toBeInTheDocument();
    expect(screen.getByText(line)).toBeInTheDocument();
}

describe('TodaySession', () => {
    it("thinks in the corner while today's read is being written", () => {
        const { container } = render(
            <TodaySession briefing={briefing('', 'processing')} />,
        );

        expect(
            container
                .querySelector('svg[data-mascot]')
                ?.getAttribute('data-mascot'),
        ).toBe('thinking');
    });

    it('draws Temari as a watermark, posed to the daily mood, with nothing reserving room beside the eyebrow', () => {
        const { container } = render(
            <TodaySession briefing={briefing('Easy 6k.')} />,
        );
        const mascot = container.querySelector('svg[data-mascot]');

        expect(mascot?.getAttribute('data-mascot')).toBe('blazing');
        expect(mascot?.getAttribute('width')).toBe('200');
        expect(screen.queryByTestId('mascot-peek-clearance')).toBeNull();
    });

    it('poses sleepy on a planned rest day regardless of the daily mood', () => {
        const { container } = render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'rest',
                    distance_km: 0,
                    segments: [],
                })}
            />,
        );
        const mascot = container.querySelector('svg[data-mascot]');

        expect(mascot?.getAttribute('data-mascot')).toBe('sleepy');
    });

    it('keeps the daily mood pose when there is no plan or the day is not rest', () => {
        const { container } = render(
            <TodaySession briefing={briefing('Easy 6k.')} today={day()} />,
        );
        const mascot = container.querySelector('svg[data-mascot]');

        expect(mascot?.getAttribute('data-mascot')).toBe('blazing');
    });

    it('leads an easy day with its heart-rate cap and keeps the pace as a hint', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({ hr_cap_bpm: 152 })}
            />,
        );

        expectSession('8', 'easy · under 152 bpm');
        expect(screen.getByText('about 6:00/km.')).toBeInTheDocument();
        expect(screen.queryByText('easy · 6:00/km')).toBeNull();
    });

    it('keeps pace as the target for an athlete still on default zones', () => {
        render(<TodaySession briefing={briefing('Easy 6k.')} today={day()} />);

        expectSession('8', 'easy · 6:00/km');
        expect(screen.queryByText(/bpm/)).toBeNull();
    });

    it('marks a sent workout beside the session with no line beneath', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day()}
                intervalsIcu="sent"
            />,
        );

        expectSession('8', 'easy · 6:00/km');
        expect(screen.getByText('on intervals.icu')).toBeInTheDocument();
        expect(screen.queryByText(/not sent/)).toBeNull();
    });

    it('marks a workout that did not go out and says why', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day()}
                intervalsIcu="no_threshold_hr"
            />,
        );

        expect(screen.getByText('not sent')).toBeInTheDocument();
        expect(
            screen.getByText(
                'not sent to intervals.icu: set your threshold heart rate there first.',
            ),
        ).toBeInTheDocument();
    });

    it('shows no intervals.icu mark on a rest day', () => {
        render(
            <TodaySession
                briefing={briefing('Rest.')}
                today={day({ session_type: 'rest', segments: [] })}
                intervalsIcu="broken"
            />,
        );

        expect(screen.queryByText('not sent')).toBeNull();
    });

    it('sets the session straight on the section, with no box nested inside', () => {
        const { container } = render(
            <TodaySession briefing={briefing('Easy 6k.')} today={day()} />,
        );
        const box = container.querySelector('#anchor-session-today');

        expect(box?.className).toBe('mt-2');
    });

    it("speaks today's lead line in the serif voice", () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.\n\nKeep it under 6:00.')}
            />,
        );

        expect(screen.getByText('Easy 6k.')).toHaveClass(
            'font-serif',
            'italic',
        );
        expect(screen.getByText('Keep it under 6:00.')).not.toHaveClass(
            'font-serif',
        );
    });

    it('renders a titled briefing as the serif headline over its story at reading size, breaks kept and lines capped at prose width', () => {
        const body = [
            'Thursday is still in the legs, and the week is two runs deep.',
            'Hold your normal pace today.',
        ].join('\n\n');
        const { container } = render(
            <TodaySession
                briefing={briefing(
                    body,
                    'done',
                    'easy 30 today, because thursday\u2019s tempo is still in the legs.',
                )}
            />,
        );

        const headline = screen.getByText(
            'easy 30 today, because thursday\u2019s tempo is still in the legs.',
        );
        const story = container.querySelector<HTMLElement>('p.narration');
        expect(headline).toHaveClass('font-serif', 'italic');
        expect(story?.textContent).toBe(
            'Thursday is still in the legs, and the week is two runs deep.',
        );

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));

        expect(story?.textContent).toBe(body.replaceAll('\n\n', ''));
        expect(story?.querySelectorAll('[data-paragraph-gap]')).toHaveLength(
            body.split('\n\n').length - 1,
        );
        expect(story).not.toHaveClass('narration-dense');
        expect(story?.closest('.whitespace-pre-line')).not.toBeNull();
        expect(story?.closest('[class*="[&_p]:max-w-prose"]')).toContainElement(
            headline,
        );
        expect(
            headline.compareDocumentPosition(story as HTMLElement) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });

    it('does not split a titled briefing body into a second headline', () => {
        const { container } = render(
            <TodaySession
                briefing={briefing(
                    'Keep it easy. Breathing loose enough to talk.\n\nDrop to a walk if HR climbs early.',
                    'done',
                    'a hook for today.',
                )}
            />,
        );

        expect(container.querySelectorAll('.font-serif')).toHaveLength(1);
        expect(container.querySelector('.narration-dense')).toBeNull();
    });

    it('still draws the session citation inside a titled briefing body', () => {
        render(
            <TodaySession
                briefing={briefing(
                    'So I am keeping this to [an easy run](session:today) today.',
                    'done',
                    'a hook for today.',
                )}
                today={day()}
                drawnAnchors={new Set(['session:today'])}
            />,
        );

        expect(
            screen.getByRole('button', { name: /show .* on this page/i }),
        ).toHaveTextContent('an easy run');
    });

    it('folds a briefing after its first sentence behind a read more toggle, keeping the session citation in both states', () => {
        render(
            <TodaySession
                briefing={briefing(
                    'So I am keeping this to [an easy run](session:today). Drop to a walk if HR climbs early.',
                    'done',
                    'a hook for today.',
                )}
                today={day()}
                drawnAnchors={new Set(['session:today'])}
            />,
        );

        const citation = () =>
            screen.getByRole('button', { name: /show .* on this page/i });
        expect(citation()).toHaveTextContent('an easy run');
        expect(
            screen.queryByText(/Drop to a walk if HR climbs early/),
        ).toBeNull();
        expect(
            screen.getByRole('button', { name: 'read more' }),
        ).toHaveAttribute('aria-expanded', 'false');

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));

        expect(citation()).toHaveTextContent('an easy run');
        expect(
            screen.getByText(/Drop to a walk if HR climbs early/),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'show less' }),
        ).toHaveAttribute('aria-expanded', 'true');

        fireEvent.click(screen.getByRole('button', { name: 'show less' }));

        expect(
            screen.queryByText(/Drop to a walk if HR climbs early/),
        ).toBeNull();
    });

    it('keeps the read more toggle on the left of the generated stamp, in one row', () => {
        const result = briefing(
            'Keep it easy today. Thursday is in the legs.',
            'done',
            'a hook for today.',
        );
        result.mascotVoice = {
            ...result.mascotVoice,
            generated_at: new Date(Date.now() - 2 * 3_600_000).toISOString(),
        };
        render(<TodaySession briefing={result} />);
        const toggle = () =>
            screen.getByRole('button', { name: /read more|show less/ });
        const stamp = screen.getByText(/generated 2 hr ago/);

        expect(toggle().parentElement).toBe(stamp.parentElement?.parentElement);

        fireEvent.click(toggle());

        expect(toggle()).toHaveTextContent('show less');
        expect(toggle().parentElement).toBe(stamp.parentElement?.parentElement);
    });

    it('shows a one-sentence briefing whole, with no read more', () => {
        render(
            <TodaySession
                briefing={briefing('Keep it easy today.', 'done', 'a hook.')}
            />,
        );

        expect(screen.getByText('Keep it easy today.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'read more' })).toBeNull();
    });

    it('folds an untitled briefing body after its first sentence, below the lead', () => {
        render(
            <TodaySession
                briefing={briefing(
                    'Easy 6k.\n\nKeep it under 6:00. Drop to a walk if HR climbs.',
                )}
            />,
        );

        expect(screen.getByText('Keep it under 6:00.')).toHaveClass(
            'narration-dense',
        );
        expect(screen.queryByText(/Drop to a walk/)).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));

        expect(
            screen.getByText(
                'Keep it under 6:00. Drop to a walk if HR climbs.',
            ),
        ).toBeInTheDocument();
    });

    it('keeps an untitled briefing in the compact lead and body rendering', () => {
        const { container } = render(
            <TodaySession
                briefing={briefing('Easy 6k.\n\nKeep it under 6:00.')}
            />,
        );

        expect(screen.getByText('Keep it under 6:00.')).toHaveClass(
            'narration-dense',
        );
        expect(container.querySelector('p.narration')).toBeNull();
        expect(
            container.querySelector('[class*="[&_p]:max-w-prose"]'),
        ).toBeNull();
    });

    it('leads with the opening line and follows with the rest', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.\n\nKeep it under 6:00.')}
            />,
        );

        expect(screen.getByText('Easy 6k.')).toBeInTheDocument();
        expect(screen.getByText('Keep it under 6:00.')).toBeInTheDocument();
    });

    it('leads with the opening sentence when the narrator skipped its paragraph break', () => {
        render(
            <TodaySession
                briefing={briefing(
                    '25.5 km this week, 5 runs, and the line still points down in fitness. that\u2019s why I\u2019m keeping this to an easy one, 25\u201335 minutes with a short warmup.',
                )}
            />,
        );

        expect(
            screen.getByText(
                '25.5 km this week, 5 runs, and the line still points down in fitness.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'that\u2019s why I\u2019m keeping this to an easy one, 25\u201335 minutes with a short warmup.',
            ),
        ).toBeInTheDocument();
    });

    it('does not mistake a decimal for the end of the opening sentence', () => {
        render(
            <TodaySession
                briefing={briefing('You ran 25.5 km. Take it easy today.')}
            />,
        );

        expect(screen.getByText('You ran 25.5 km.')).toBeInTheDocument();
        expect(screen.getByText('Take it easy today.')).toBeInTheDocument();
    });

    it('says it is reading while the very first briefing is being written', () => {
        const first = briefing('', 'queued');
        first.firstRead = true;
        first.mascotVoice.content = null;

        render(<TodaySession briefing={first} />);

        expect(
            screen.getByText('temari is reading your first week\u2026'),
        ).toBeInTheDocument();
    });

    it('stays silent for a pending briefing once one has been narrated', () => {
        const later = briefing('', 'pending');
        later.mascotVoice.content = null;

        const { container } = render(<TodaySession briefing={later} />);

        expect(
            screen.queryByText('temari is reading your first week\u2026'),
        ).not.toBeInTheDocument();
        const blocks = Array.from(
            container.querySelector('section')?.children ?? [],
        ).filter((child) => child.tagName.toLowerCase() !== 'svg');
        expect(blocks).toHaveLength(1);
    });

    it("offers today's own override under the prescription", async () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'easy',
                    override: {
                        kind: 'readiness_ease',
                        state: 'offered',
                        label: "i'm ready",
                        reason: 'quality can wait.',
                    },
                })}
            />,
        );

        expect(
            await screen.findByRole('button', { name: "i'm ready" }),
        ).toBeInTheDocument();
    });

    it("leaves today's dropped session to the plan page", () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'easy',
                    override: {
                        kind: 'weekly_drop',
                        state: 'offered',
                        label: "bring back sunday's tempo",
                        reason: 'one less quality session.',
                    },
                })}
            />,
        );

        expect(
            screen.queryByRole('button', { name: "bring back sunday's tempo" }),
        ).not.toBeInTheDocument();
    });

    it('swaps the prescription and the voice for the skip and its restore on a skipped today', () => {
        const { container } = render(
            <TodaySession
                briefing={briefing('Easy run, 2.6 km. Keep it chatty.')}
                today={day({ skipped: true })}
            />,
        );

        expect(screen.getByText('skipped today')).toBeInTheDocument();
        expect(
            screen.getByText("it won't be scored or count against your week."),
        ).toBeInTheDocument();
        expect(container.querySelector('#anchor-session-today')).toBeNull();
        expect(container.querySelector('.text-stat')).toBeNull();
        expect(screen.queryByText('Easy run, 2.6 km.')).toBeNull();
    });

    it('restores a skipped today through the plan session edit, holding the button while it sends', () => {
        vi.mocked(router.patch).mockImplementationOnce(
            (_url, _data, options) => {
                options?.onStart?.({} as never);
            },
        );
        render(
            <TodaySession
                briefing={briefing('Easy run, 2.6 km.')}
                today={day({ id: 31, skipped: true })}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'restore' }));

        expect(vi.mocked(router.patch).mock.calls.at(-1)?.slice(0, 2)).toEqual([
            '/plan/sessions/31',
            { skipped: false, pinned: false },
        ]);
        expect(screen.getByRole('button', { name: 'restore' })).toBeDisabled();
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
                        props: { flash: { success: null, error: null, info } },
                    } as never);
                },
            );
            render(
                <TodaySession
                    briefing={briefing('Easy run, 2.6 km.')}
                    today={day({ id: 31, skipped: true })}
                />,
            );

            fireEvent.click(screen.getByRole('button', { name: 'restore' }));

            expect(vi.mocked(showToast).mock.calls).toEqual(
                toasts.map((message) => [message]),
            );
        },
    );

    it('labels the block as today', () => {
        render(<TodaySession briefing={briefing('Easy 6k.')} />);

        expect(screen.getByText('Today')).toBeInTheDocument();
    });

    it('renders a lead-only voice with no body paragraph', () => {
        render(<TodaySession briefing={briefing('“Just an easy one.”')} />);

        expect(screen.getByText('Just an easy one.')).toBeInTheDocument();
    });

    it('emits no voice when the content is whitespace only', () => {
        render(<TodaySession briefing={briefing('\n\n   \n\n')} />);

        expect(screen.getByText('Today')).toBeInTheDocument();
        expect(screen.queryByText(/Easy/)).not.toBeInTheDocument();
    });

    it('shows the thinking skeleton while the block is still queued', () => {
        render(<TodaySession briefing={briefing('', 'queued')} />);

        expect(screen.getByRole('status')).toBeInTheDocument();
    });

    it('states the session, its distance and its pace above the voice', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({ session_type: 'long', distance_km: 15 })}
            />,
        );

        expectSession('15', 'long run · 6:00/km');
    });

    it('keeps a pinned day leading and shows the safety advice as one line, not a second session', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'long',
                    distance_km: 15,
                    pinned: true,
                    advice_note:
                        'Rest is the advice after the pain you reported.',
                })}
            />,
        );

        expectSession('15', 'long run · 6:00/km');
        expect(screen.queryByText('eased today')).not.toBeInTheDocument();
        expect(
            screen.getByText('Rest is the advice after the pain you reported.'),
        ).toHaveClass('text-text-2');
    });

    it('leads a time trial with its own label, the aim and what it is for', () => {
        render(
            <TodaySession
                briefing={briefing('Trial today.')}
                today={day({
                    purpose:
                        'aim around 23:30. checks your fitness so your paces stay honest.',
                    session_type: 'interval',
                    distance_km: 5,
                    time_trial: { distance_m: 5_000, aim_time_sec: 1_410 },
                    segments: [
                        {
                            key: 'main',
                            minutes: 23.5,
                            zone: 'Z5',
                            pace_label: 'interval',
                            km: 5,
                            pace_sec_per_km: 282,
                        },
                    ],
                })}
            />,
        );

        expectSession('5', 'time trial · 4:42/km');
        expect(
            screen.getByText(
                'warm up first like you would before a race, then record the trial as its own run if you can.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'aim around 23:30. checks your fitness so your paces stay honest.',
            ),
        ).toBeInTheDocument();
    });

    it('leads goal-pace work with its own label and the goal pace as the target', () => {
        render(
            <TodaySession
                briefing={briefing('Goal pace today.')}
                today={day({
                    purpose: 'rehearsing your half marathon goal pace.',
                    session_type: 'tempo',
                    goal_pace: 'half',
                    segments: [
                        {
                            key: 'main',
                            minutes: 30,
                            zone: 'Z4',
                            pace_label: 'threshold',
                            km: 6,
                            pace_sec_per_km: 299,
                        },
                    ],
                })}
            />,
        );

        expectSession('8', 'goal pace · 30 min (~6 km) at 4:59/km');
        expect(
            screen.getByText('rehearsing your half marathon goal pace.'),
        ).toBeInTheDocument();
    });

    it('leads stepping-stone work with its own label and the stepping-stone pace as the target', () => {
        render(
            <TodaySession
                briefing={briefing('Stepping stone today.')}
                today={day({
                    purpose:
                        'rehearsing your half marathon stepping-stone pace.',
                    session_type: 'tempo',
                    goal_pace: 'half',
                    stepping_stone: true,
                    segments: [
                        {
                            key: 'main',
                            minutes: 30,
                            zone: 'Z4',
                            pace_label: 'threshold',
                            km: 6,
                            pace_sec_per_km: 290,
                        },
                    ],
                })}
            />,
        );

        expectSession('8', 'stepping-stone pace · 30 min (~6.2 km) at 4:50/km');
        expect(
            screen.getByText(
                'rehearsing your half marathon stepping-stone pace.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/goal pace/)).not.toBeInTheDocument();
    });

    /** The real case: a tempo eased to easy with its distance held leads as the easy run. */
    it('leads with the eased session, the original only as context, and the clamp line as why', () => {
        const { container } = render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'easy',
                    distance_km: 6.4,
                    segments: [
                        {
                            key: 'main',
                            minutes: 43,
                            zone: 'Z2',
                            pace_label: 'easy',
                            km: 6.4,
                            pace_sec_per_km: 403,
                        },
                    ],
                    eased_from: {
                        session_type: 'tempo',
                        distance_km: null,
                        voice: 'you ran hard yesterday, so today runs easy.',
                    },
                })}
            />,
        );

        expectSession('6.4', 'easy · 6:43/km');
        // The type change reads as a labelled delta — the replaced type
        // struck through, the eased-into type at normal weight.
        expect(screen.getByText('type')).toBeInTheDocument();
        expect(container).toHaveTextContent(/tempo\s*→\s*easy/);
        expect(
            screen.queryByText('km', { selector: '.text-label-micro' }),
        ).not.toBeInTheDocument();
        expect(screen.getByText('eased')).toBeInTheDocument();
        expect(
            screen.getByText('you ran hard yesterday, so today runs easy.'),
        ).toBeInTheDocument();
        expect(screen.queryByText('eased today')).not.toBeInTheDocument();
    });

    /** The eased pace already sits in the session line; the block below states the step-down and why. */
    it('shows the eased pace in the session line, with the step-down and its note', () => {
        const { container } = render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'long',
                    distance_km: 20,
                    segments: [
                        {
                            key: 'main',
                            minutes: 133,
                            zone: 'Z2',
                            pace_label: 'easy',
                            km: 20,
                            pace_sec_per_km: 400,
                        },
                    ],
                    pace_eased_from: {
                        pace_sec_per_km: 360,
                        voice: "your form's a little flat, so run this one at the easy end of your range.",
                    },
                })}
            />,
        );

        expectSession('20', 'long run · 6:40/km');
        expect(screen.getByText('pace')).toBeInTheDocument();
        expect(container).toHaveTextContent('6:00');
        expect(container).toHaveTextContent('6:40/km');
        // No directional arrow or colour for a pace delta.
        expect(screen.getByText('→')).toHaveClass('text-text-2');
        expect(screen.queryByText('↑')).not.toBeInTheDocument();
        expect(screen.queryByText('↓')).not.toBeInTheDocument();
        expect(screen.getByText('eased')).toBeInTheDocument();
        expect(
            screen.getByText(
                "your form's a little flat, so run this one at the easy end of your range.",
            ),
        ).toBeInTheDocument();
    });

    it('drops the pace-ease voice, but keeps the pace arrow, once the day is credited', () => {
        const { container } = render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    status: 'done',
                    session_type: 'long',
                    distance_km: 20,
                    segments: [
                        {
                            key: 'main',
                            minutes: 133,
                            zone: 'Z2',
                            pace_label: 'easy',
                            km: 20,
                            pace_sec_per_km: 400,
                        },
                    ],
                    pace_eased_from: { pace_sec_per_km: 360, voice: null },
                })}
            />,
        );

        expect(container).toHaveTextContent('6:00');
        expect(container).toHaveTextContent('6:40/km');
    });

    it('names a rest day with no distance or pace hung off it', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'rest',
                    distance_km: 0,
                    segments: [],
                })}
            />,
        );

        expect(screen.getByText('rest')).toBeInTheDocument();
    });

    it("states the rest-day ease pace fact when it's shipped", () => {
        const { container } = render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'rest',
                    distance_km: 0,
                    segments: [],
                })}
                restDayEasePace={{ deltaSecPerKm: 12, direction: 'quicker' }}
            />,
        );

        expect(
            screen.getByText(/your easy runs after a rest day go/),
        ).toBeInTheDocument();
        expect(screen.getByText('0:12/km')).toHaveClass('font-mono');
        expect(container).toHaveTextContent(
            'your easy runs after a rest day go 0:12/km quicker',
        );
    });

    it('says nothing about rest-day ease pace when the stat is null', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'rest',
                    distance_km: 0,
                    segments: [],
                })}
            />,
        );

        expect(
            screen.queryByText(/your easy runs after a rest day go/),
        ).not.toBeInTheDocument();
    });

    it('never shows the rest-day ease pace fact on a training day', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day()}
                restDayEasePace={{ deltaSecPerKm: 12, direction: 'quicker' }}
            />,
        );

        expect(
            screen.queryByText(/your easy runs after a rest day go/),
        ).not.toBeInTheDocument();
    });

    /**
     * Once the day is credited, the prescribed pace shows on its own line,
     * labelled beside the run's own credited pace.
     */
    it('states both figures once the day has been judged, with the pace labelled', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    status: 'done',
                    compliance_score: 100,
                    distance_km: 8,
                    prescribed_km: 6,
                    actual_km: 6.4,
                    ran_pace_sec_per_km: 380,
                })}
            />,
        );

        expect(screen.getByText('easy')).toBeInTheDocument();
        expect(screen.getByText('asked 6 km · 6:00/km')).toBeInTheDocument();
        expect(screen.getByText('ran 6.4 km · 6:20/km')).toBeInTheDocument();
    });

    it('explains what a judged run came to against the advice, in the grading words', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    status: 'overreached',
                    compliance_score: 103,
                    distance_km: 4,
                    prescribed_km: 4,
                    actual_km: 6.9,
                    ran_pace_sec_per_km: 433,
                    ran_hot: true,
                    result_note:
                        'an unplanned hard effort, harder than the easy effort the day asked for.',
                })}
            />,
        );

        expect(
            screen.getByText(
                'an unplanned hard effort, harder than the easy effort the day asked for.',
            ),
        ).toBeInTheDocument();
    });

    /** Once today has a run logged but hasn't been graded yet, the hero number
     *  is what was run, with the plan's ask beside it as the label. */
    it('leads with the ran km once today has a run but is not yet judged', () => {
        render(
            <TodaySession
                briefing={briefing('Easy 6k.')}
                today={day({
                    session_type: 'long',
                    distance_km: 15,
                    actual_km: 12.3,
                })}
            />,
        );

        expectSession('12.3', 'long run · 6:00/km');
        expect(screen.getByText('/ 15 km planned')).toBeInTheDocument();
    });

    it('draws no prescription when no plan covers today', () => {
        const { container } = render(
            <TodaySession briefing={briefing('Easy 6k.')} />,
        );

        expect(screen.getByText('Easy 6k.')).toBeInTheDocument();
        expect(
            container.querySelector('#anchor-session-today'),
        ).not.toBeInTheDocument();
    });

    it("carries the citation anchor the briefing's prose points at", () => {
        const { container } = render(
            <TodaySession briefing={briefing('Easy 6k.')} today={day()} />,
        );

        expect(
            container.querySelector('#anchor-session-today'),
        ).toBeInTheDocument();
    });

    it("lays out today's shape and says what it is for before the run", () => {
        render(
            <TodaySession
                briefing={briefing('fine.')}
                today={day({
                    purpose:
                        'comfortably hard. teaches you to hold a pace without tipping over.',
                    session_type: 'tempo',
                    prescription_why: 'a notch down. the last one ran too hot.',
                    segments: [
                        {
                            key: 'warmup',
                            minutes: 15,
                            zone: 'Z2',
                            pace_label: 'easy',
                            km: 2.2,
                            pace_sec_per_km: 400,
                        },
                        {
                            key: 'main',
                            minutes: 20,
                            zone: 'Z4',
                            pace_label: 'threshold',
                            km: 4,
                            pace_sec_per_km: 300,
                        },
                    ],
                })}
            />,
        );

        expect(
            screen.getByText('15 min warm-up → 20 min (~4 km) at 5:00/km'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(/comfortably hard\. teaches you to hold a pace/),
        ).toBeInTheDocument();
        expect(
            screen.getByText('a notch down. the last one ran too hot.', {
                exact: false,
            }),
        ).toBeInTheDocument();
    });

    it('drops the shape once the day is credited', () => {
        render(
            <TodaySession
                briefing={briefing('fine.')}
                today={day({
                    purpose:
                        "easy means easy. slow enough to talk, that's the whole point.",
                    status: 'done',
                    prescribed_km: 8,
                    actual_km: 8,
                    credited_km: 8,
                })}
            />,
        );

        expect(screen.queryByText(/easy means easy/)).not.toBeInTheDocument();
    });

    it.each([
        ['rain', 'rain likely at 6 am, dry by 8 am', 'CloudRain'],
        ['heat', 'unusually hot at 5 pm', 'Thermometer'],
    ] as const)('puts a %s line under the session', (kind, line, icon) => {
        render(
            <TodaySession
                briefing={briefing('fine.')}
                today={day()}
                weatherLine={{ kind, line }}
            />,
        );

        expect(
            screen.getByText(line).querySelector(`[data-icon="${icon}"]`),
        ).toBeInTheDocument();
    });

    it('drops the weather line with the session once the day is skipped', () => {
        render(
            <TodaySession
                briefing={briefing('fine.')}
                today={day({ skipped: true })}
                weatherLine={{ kind: 'rain', line: 'rain likely at 6 am' }}
            />,
        );

        expect(screen.queryByText(/rain likely/)).not.toBeInTheDocument();
    });
});
