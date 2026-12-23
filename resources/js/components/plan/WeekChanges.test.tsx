import { router } from '@inertiajs/react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { editablePlanDay } from '@/components/catalogue/fixtures';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';

import WeekChanges from './WeekChanges';

preloadIslands(nudgeDialog);

const unchanged = editablePlanDay({ date: '2026-06-15', session_type: 'easy' });

const dropped = editablePlanDay({
    id: 4,
    date: '2026-06-18',
    session_type: 'easy',
    dropped_from: { session_type: 'tempo', time_trial: false },
    override: {
        kind: 'weekly_drop',
        state: 'locked',
        blocker: 'race week',
        reason: 'one less quality session.',
    },
});

describe('WeekChanges', () => {
    it('shows nothing on a week the plan left as written', () => {
        const { container } = render(
            <WeekChanges days={[unchanged]} onSelect={vi.fn()} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('says how many days changed and what they share on one line', () => {
        render(
            <WeekChanges
                days={[
                    unchanged,
                    dropped,
                    { ...dropped, id: 5, date: '2026-06-19' },
                ]}
                onSelect={vi.fn()}
            />,
        );

        const line = screen.getByRole('button');
        expect(line).toHaveTextContent('2 days changed');
        expect(line).toHaveTextContent('thu and fri, tempo → easy');
        expect(line).not.toHaveTextContent('can bring back');
    });

    it('opens to each day as was → now with the rule that locks it, and shows the day', () => {
        const onSelect = vi.fn();
        render(<WeekChanges days={[unchanged, dropped]} onSelect={onSelect} />);
        fireEvent.click(screen.getByRole('button', { name: /1 day changed/ }));

        expect(
            screen.getByText("can't bring back: race week"),
        ).toBeInTheDocument();
        expect(screen.getByText('one less quality session.')).toBeVisible();

        fireEvent.click(screen.getByRole('button', { name: /^thu/ }));
        expect(onSelect).toHaveBeenCalledExactlyOnceWith('2026-06-18');
    });

    it('brings a session back from the opened line', async () => {
        vi.mocked(router.post).mockClear();
        render(
            <WeekChanges
                days={[
                    {
                        ...dropped,
                        override: {
                            kind: 'weekly_drop',
                            state: 'offered',
                            label: "bring back thursday's tempo",
                            reason: 'one less quality session.',
                        },
                    },
                ]}
                onSelect={vi.fn()}
            />,
        );
        const line = screen.getByRole('button');
        expect(line).toHaveTextContent('can bring back');

        fireEvent.click(line);
        fireEvent.click(
            screen.getByRole('button', { name: "bring back thursday's tempo" }),
        );
        fireEvent.click(
            within(await screen.findByRole('dialog')).getByRole('button', {
                name: 'confirm',
            }),
        );

        expect(vi.mocked(router).post.mock.calls[0]?.[0]).toBe(
            '/plan/sessions/4/override',
        );
    });

    it('gives the plain reason for a change with nothing to bring back', () => {
        render(
            <WeekChanges
                days={[
                    {
                        ...unchanged,
                        status: 'planned',
                        distance_km: 4.3,
                        asked_km: 5.2,
                    },
                ]}
                onSelect={vi.fn()}
            />,
        );
        const line = screen.getByRole('button');
        expect(line).toHaveTextContent('mon, 5.2 → 4.3 km');

        fireEvent.click(line);
        expect(
            screen.getByText('trimmed: ahead on the week.'),
        ).toBeInTheDocument();
    });

    it('counts a session that only lost hard minutes, and opens to why', () => {
        const voice =
            'keep the tempo intent with 12 hard minutes instead of 20.';
        render(
            <WeekChanges
                days={[
                    {
                        ...unchanged,
                        session_type: 'tempo',
                        eased_from: {
                            session_type: 'tempo',
                            distance_km: null,
                            voice,
                        },
                    },
                ]}
                onSelect={vi.fn()}
            />,
        );
        const line = screen.getByRole('button');
        expect(line).toHaveTextContent('mon, tempo → lighter tempo');

        fireEvent.click(line);
        expect(screen.getByText(voice)).toBeInTheDocument();
    });

    it("counts next week's session already set to run easy", () => {
        render(
            <WeekChanges
                days={[
                    {
                        ...unchanged,
                        pending_drop: {
                            session_type: 'tempo',
                            time_trial: false,
                            why: "friday's long run went 18 min over your heart-rate cap",
                            blocker: null,
                        },
                    },
                ]}
                onSelect={vi.fn()}
            />,
        );

        expect(screen.getByRole('button')).toHaveTextContent(
            'mon, tempo → easy',
        );
    });
});
