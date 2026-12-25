import type { ComponentProps } from 'react';

import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { makeDay, makeRestDay } from '@/test/weekPlan';

import TodayNotes from './TodayNotes';

function renderNotes(props: Partial<ComponentProps<typeof TodayNotes>> = {}) {
    return render(
        <TodayNotes
            day={makeDay()}
            weatherLine={null}
            budgetNote={null}
            intervalsIcu={null}
            {...props}
        />,
    );
}

describe('TodayNotes', () => {
    it('draws nothing on a day with nothing to say', () => {
        const { container } = renderNotes({ intervalsIcu: 'sent' });

        expect(container).toBeEmptyDOMElement();
    });

    it.each([
        ['rain', 'rain likely at 6 am, dry by 8 am', 'CloudRain'],
        ['heat', 'unusually hot at 5 pm', 'Thermometer'],
    ] as const)('shows a %s line with its own icon', (kind, line, icon) => {
        renderNotes({ weatherLine: { kind, line } });

        expect(
            screen.getByText(line).querySelector(`[data-icon="${icon}"]`),
        ).toBeInTheDocument();
    });

    it('shows an eased session against what it replaced, and why', () => {
        const { container } = renderNotes({
            day: makeDay({
                distance_km: 6.4,
                eased_from: {
                    session_type: 'tempo',
                    distance_km: null,
                    voice: 'you ran hard yesterday, so today runs easy.',
                },
            }),
        });

        expect(container).toHaveTextContent(/type\s*tempo\s*→\s*easy\s*eased/);
        expect(screen.queryByText('km')).not.toBeInTheDocument();
        expect(
            screen.getByText('you ran hard yesterday, so today runs easy.'),
        ).toBeInTheDocument();
    });

    it('shows a shortened session as a drop in distance', () => {
        const { container } = renderNotes({
            day: makeDay({
                distance_km: 6,
                eased_from: {
                    session_type: 'easy',
                    distance_km: 9,
                    voice: null,
                },
            }),
        });

        expect(container).toHaveTextContent(/km\s*9\.0\s*↓\s*6\.0/);
    });

    it('shows an eased pace without calling it up or down', () => {
        const { container } = renderNotes({
            day: makeDay({
                pace_eased_from: {
                    pace_sec_per_km: 330,
                    voice: 'run this one at the easy end of your range.',
                },
            }),
        });

        expect(container).toHaveTextContent('5:30');
        expect(container).toHaveTextContent('6:00/km');
        expect(container).not.toHaveTextContent(/[↑↓]/);
        expect(
            screen.getByText('run this one at the easy end of your range.'),
        ).toBeInTheDocument();
    });

    it('keeps the pace step after the run, when its reason is gone', () => {
        const { container } = renderNotes({
            day: makeDay({
                pace_eased_from: { pace_sec_per_km: 330, voice: null },
            }),
        });

        expect(container).toHaveTextContent('5:30');
        expect(container.querySelector('.text-pretty')).toBeNull();
    });

    it.each([
        {
            eased_from: {
                session_type: 'easy',
                distance_km: null,
                voice: null,
            },
        },
        {
            segments: [],
            pace_eased_from: { pace_sec_per_km: null, voice: null },
        },
    ])('draws no empty card for an ease with nothing left to show', (ease) => {
        const { container } = renderNotes({ day: makeDay(ease) });

        expect(container).toBeEmptyDOMElement();
    });

    it('lists the result, the safety advice, the hard minutes and a failed sync', () => {
        renderNotes({
            day: makeDay({
                result_note: 'harder than the easy effort the day asked for.',
                advice_note: 'rest is the advice after the pain you reported.',
            }),
            budgetNote: '9 hard min left this week, so today stays easy.',
            intervalsIcu: 'no_threshold_hr',
        });

        expect(
            screen.getByText('harder than the easy effort the day asked for.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('rest is the advice after the pain you reported.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('9 hard min left this week, so today stays easy.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(/^not sent to intervals\.icu/),
        ).toBeInTheDocument();
    });

    it('leaves a sync problem out on a rest day, which has nothing to send', () => {
        const { container } = renderNotes({
            day: makeRestDay(),
            intervalsIcu: 'broken',
        });

        expect(container).toBeEmptyDOMElement();
    });

    it("offers today's own override", async () => {
        renderNotes({
            day: makeDay({
                override: {
                    kind: 'readiness_ease',
                    state: 'offered',
                    label: "i'm ready",
                    reason: 'quality can wait.',
                },
            }),
        });

        expect(
            await screen.findByRole('button', { name: "i'm ready" }),
        ).toBeInTheDocument();
    });

    it("leaves the week's dropped session to the plan page", () => {
        const { container } = renderNotes({
            day: makeDay({
                override: {
                    kind: 'weekly_drop',
                    state: 'offered',
                    label: "bring back sunday's tempo",
                    reason: 'one less quality session.',
                },
            }),
        });

        expect(container).toBeEmptyDOMElement();
    });
});
