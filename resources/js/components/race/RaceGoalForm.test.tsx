import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { RACE_DEMO_BLOCKED } from '@/lib/raceGoal';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import RaceGoalForm from './RaceGoalForm';

preloadIslands(nudgeDialog);

const RACE = {
    race_date: '2026-12-06',
    distance_m: 10_000,
    goal_time_sec: 3_000,
    name: 'Jakarta 10K',
};

const PROJECTION = {
    predicted_sec: 3_100,
    low_sec: 2_900,
    high_sec: 3_300,
    sample_size: 2,
    confidence: 'medium' as const,
    window: 'recent' as const,
};

function lastPostCall() {
    return vi.mocked(router.post).mock.calls.at(-1);
}

async function submitAndConfirm(label: string) {
    fireEvent.click(screen.getByRole('button', { name: label }));
    fireEvent.click(
        await screen.findByRole('button', { name: 'save and replan' }),
    );
}

beforeEach(() => {
    vi.mocked(router.post).mockClear();
});

describe('RaceGoalForm', () => {
    it('labels itself for creating a race when there is none', () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(screen.getByText('set your race')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'set race' }),
        ).toBeInTheDocument();
    });

    it('labels itself for editing once a race is set', () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(screen.getByText('edit your race')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'update race' }),
        ).toBeInTheDocument();
    });

    it('keeps an emptied duration field empty while typing and counts it as 0 on blur', () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );
        const minutes = screen.getByLabelText<HTMLInputElement>('Minutes');

        fireEvent.change(minutes, { target: { value: '' } });
        expect(minutes.value).toBe('');
        expect(
            screen.getByText('goal time has to be at least 5 minutes.'),
        ).toBeInTheDocument();

        fireEvent.change(minutes, { target: { value: '4' } });
        expect(minutes.value).toBe('4');

        fireEvent.change(minutes, { target: { value: '' } });
        fireEvent.blur(minutes);
        expect(minutes.value).toBe('0');
    });

    it('submits the form with distance in meters and goal time in seconds', async () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Race day'), {
            target: { value: '2026-12-25' },
        });
        fireEvent.click(screen.getByRole('button', { name: '5K' }));
        fireEvent.change(screen.getByLabelText('Hours'), {
            target: { value: '0' },
        });
        fireEvent.change(screen.getByLabelText('Minutes'), {
            target: { value: '25' },
        });
        fireEvent.change(screen.getByLabelText('Seconds'), {
            target: { value: '30' },
        });
        fireEvent.change(screen.getByLabelText('Name (optional)'), {
            target: { value: 'Christmas 5K' },
        });

        await submitAndConfirm('set race');

        const call = lastPostCall();
        expect(call?.[0]).toBe('/race');
        expect(call?.[1]).toEqual({
            race_date: '2026-12-25',
            distance_m: 5_000,
            goal_time_sec: 1_530,
            name: 'Christmas 5K',
        });
    });

    it('accepts a custom distance typed directly, not just a preset pill', async () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        // race_date is required for the native form submit event to fire at
        // all — without it the click never reaches router.post.
        fireEvent.change(screen.getByLabelText('Race day'), {
            target: { value: '2026-12-25' },
        });
        fireEvent.change(
            screen.getByLabelText('Custom distance in kilometers'),
            { target: { value: '15' } },
        );
        await submitAndConfirm('set race');

        expect(lastPostCall()?.[1]).toMatchObject({ distance_m: 15_000 });
    });

    it('asks before a save that rebuilds the plan, and cancel sends nothing', async () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Race day'), {
            target: { value: '2026-12-25' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'set race' }));

        expect(
            await screen.findByRole('dialog', { name: 'save and replan?' }),
        ).toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'not now' }));
        expect(router.post).not.toHaveBeenCalled();
    });

    it('posts once when the replan is confirmed', async () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Race day'), {
            target: { value: '2026-12-25' },
        });
        await submitAndConfirm('set race');

        expect(router.post).toHaveBeenCalledOnce();
    });

    it('saves a change that keeps the date and goal time without asking', () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Name (optional)'), {
            target: { value: 'Jakarta Night 10K' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'update race' }));

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(router.post).toHaveBeenCalledOnce();
        expect(lastPostCall()?.[1]).toMatchObject({
            name: 'Jakarta Night 10K',
        });
    });

    it('reports a successful save to its owner', () => {
        const onSaved = vi.fn();
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={onSaved}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'update race' }));
        expect(onSaved).not.toHaveBeenCalled();

        lastPostCall()?.[2]?.onSuccess?.({} as never);
        expect(onSaved).toHaveBeenCalledOnce();
    });

    it('sends a null name when left blank', async () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Race day'), {
            target: { value: '2026-12-25' },
        });
        await submitAndConfirm('set race');

        expect(lastPostCall()?.[1]).toMatchObject({ name: null });
    });

    it('shows a saving state between the router request starting and finishing', async () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Race day'), {
            target: { value: '2026-12-25' },
        });
        await submitAndConfirm('set race');

        const options = lastPostCall()?.[2] as {
            onStart: () => void;
            onFinish: () => void;
        };

        act(() => options.onStart());
        expect(screen.getByRole('button', { name: 'saving…' })).toBeDisabled();

        act(() => options.onFinish());
        expect(
            screen.getByRole('button', { name: 'set race' }),
        ).not.toBeDisabled();
    });

    it('refuses to submit a goal time the server would reject outright', () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Minutes'), {
            target: { value: '0' },
        });

        expect(screen.getByRole('button', { name: 'set race' })).toBeDisabled();
        expect(
            screen.getByText('goal time has to be at least 5 minutes.'),
        ).toBeInTheDocument();
    });

    it('stops the date picker short of a race day the server would reject', () => {
        setMockPage({ today: '2026-10-02' });
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(screen.getByLabelText('Race day')).toHaveAttribute(
            'min',
            '2026-10-03',
        );
    });

    it('warns without blocking submission when the goal implies an implausible pace', () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={PROJECTION}
                onSaved={() => {}}
            />,
        );

        // 10K in 25:00 = 150 sec/km, under the world-record-pace floor.
        fireEvent.change(screen.getByLabelText('Minutes'), {
            target: { value: '25' },
        });
        fireEvent.change(screen.getByLabelText('Seconds'), {
            target: { value: '0' },
        });

        expect(
            screen.getByText(/quicker than world-record pace/),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'update race' }),
        ).not.toBeDisabled();
    });

    it("warns when the goal is well ahead of the athlete's own projected range for the same distance", () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={PROJECTION}
                onSaved={() => {}}
            />,
        );

        // 10K in 33:20 = 200 sec/km: a plausible pace, but well inside
        // PERSONALIZED_STRETCH_RATIO of the projection's own low_sec (2,900).
        fireEvent.change(screen.getByLabelText('Minutes'), {
            target: { value: '33' },
        });
        fireEvent.change(screen.getByLabelText('Seconds'), {
            target: { value: '20' },
        });

        expect(
            screen.getByText(/well ahead of your own projected range/),
        ).toBeInTheDocument();
    });

    it('stays quiet about ambition once the custom distance no longer matches the projection', () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={PROJECTION}
                onSaved={() => {}}
            />,
        );

        fireEvent.change(screen.getByLabelText('Minutes'), {
            target: { value: '33' },
        });
        fireEvent.change(screen.getByLabelText('Seconds'), {
            target: { value: '20' },
        });
        fireEvent.change(
            screen.getByLabelText('Custom distance in kilometers'),
            { target: { value: '15' } },
        );

        expect(
            screen.queryByText(/well ahead of your own projected range/),
        ).not.toBeInTheDocument();
    });

    it('pre-fills from the active race for editing', () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(screen.getByLabelText<HTMLInputElement>('Race day').value).toBe(
            '2026-12-06',
        );
        expect(
            screen.getByLabelText<HTMLInputElement>('Name (optional)').value,
        ).toBe('Jakarta 10K');
        expect(screen.getByLabelText<HTMLInputElement>('Minutes').value).toBe(
            '50',
        );
    });

    it('offers no choice of intent when there is no race to update', () => {
        render(
            <RaceGoalForm
                hasRace={false}
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'update this race' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'add a new race' }),
        ).not.toBeInTheDocument();
    });

    it('defaults to updating the current race with its distance held', async () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'update this race' }),
        ).toHaveAttribute('aria-pressed', 'true');
        expect(
            screen.getByRole('button', { name: 'add a new race' }),
        ).toHaveAttribute('aria-pressed', 'false');
        expect(screen.getByRole('button', { name: '5K' })).toBeDisabled();
        expect(
            screen.getByLabelText('Custom distance in kilometers'),
        ).toBeDisabled();

        fireEvent.change(screen.getByLabelText('Minutes'), {
            target: { value: '48' },
        });
        await submitAndConfirm('update race');

        expect(lastPostCall()?.[1]).toEqual({
            race_date: '2026-12-06',
            distance_m: 10_000,
            goal_time_sec: 2_880,
            name: 'Jakarta 10K',
            intent: 'update',
        });
    });

    it('starts on a blank new race once the current one was run, still offering to update it', () => {
        render(
            <RaceGoalForm
                hasRace
                race={{ ...RACE, ran: true }}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'add a new race' }),
        ).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByLabelText('Race day')).toHaveValue('');
        expect(screen.getByLabelText('Name (optional)')).toHaveValue('');
        expect(screen.getByRole('button', { name: '5K' })).toBeEnabled();

        fireEvent.click(
            screen.getByRole('button', { name: 'update this race' }),
        );
        expect(screen.getByLabelText('Name (optional)')).toHaveValue(
            'Jakarta 10K',
        );
        expect(
            screen.getByRole('button', { name: 'update race' }),
        ).toBeInTheDocument();
    });

    it('updates a race that was run when an offer on the page opened the form', () => {
        render(
            <RaceGoalForm
                hasRace
                race={{ ...RACE, ran: true }}
                projection={null}
                prefill={{ race_date: '2027-01-10' }}
                onSaved={() => {}}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'update this race' }),
        ).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByLabelText('Race day')).toHaveValue('2027-01-10');
    });

    it('starts a blank new race on "add a new race" and posts that intent', async () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'add a new race' }));

        expect(screen.getByLabelText<HTMLInputElement>('Race day').value).toBe(
            '',
        );
        expect(
            screen.getByLabelText<HTMLInputElement>('Name (optional)').value,
        ).toBe('');
        expect(screen.getByRole('button', { name: '5K' })).not.toBeDisabled();

        fireEvent.change(screen.getByLabelText('Race day'), {
            target: { value: '2027-03-14' },
        });
        fireEvent.click(screen.getByRole('button', { name: '5K' }));
        await submitAndConfirm('add race');

        expect(lastPostCall()?.[1]).toMatchObject({
            race_date: '2027-03-14',
            distance_m: 5_000,
            intent: 'new',
        });
    });

    it.each([
        ['race_date', 'Race day', "that's further out than we can plan for."],
        [
            'distance_m',
            'Custom distance in kilometers',
            'A different distance is a different race.',
        ],
        [
            'goal_time_sec',
            'Hours',
            'Goal time should be between 5 minutes and 72 hours.',
        ],
        ['name', 'Name (optional)', 'The name may not be greater than 120.'],
    ])(
        'shows the server error for %s beside its field',
        (field, control, message) => {
            setMockPage({ errors: { [field]: message } });
            render(
                <RaceGoalForm
                    hasRace={false}
                    race={null}
                    projection={null}
                    onSaved={() => {}}
                />,
            );

            const error = screen.getByText(message);
            expect(error).toHaveAttribute('role', 'alert');
            expect(error.closest('div')).toContainElement(
                screen.getByLabelText(control),
            );
        },
    );

    it('shows the server error for intent beside the intent choice', () => {
        setMockPage({ errors: { intent: 'The selected intent is invalid.' } });
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        const error = screen.getByText('The selected intent is invalid.');
        expect(error.closest('div')).toContainElement(
            screen.getByRole('group', { name: 'what are you changing?' }),
        );
    });

    it('restores the current race when switching back to updating it', () => {
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'add a new race' }));
        fireEvent.click(
            screen.getByRole('button', { name: 'update this race' }),
        );

        expect(screen.getByLabelText<HTMLInputElement>('Race day').value).toBe(
            '2026-12-06',
        );
        expect(
            screen.getByRole('button', { name: 'update race' }),
        ).toBeVisible();
    });

    it('keeps the edit wording and typed values while the deferred race reloads', () => {
        const { rerender } = render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={PROJECTION}
                onSaved={() => {}}
            />,
        );
        fireEvent.change(screen.getByLabelText('Minutes'), {
            target: { value: '45' },
        });
        fireEvent.change(screen.getByLabelText('Name (optional)'), {
            target: { value: 'Typed name' },
        });

        rerender(
            <RaceGoalForm
                hasRace
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );

        expect(screen.getByText('edit your race')).toBeInTheDocument();
        expect(screen.queryByText('set your race')).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'update race' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'update this race' }),
        ).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: '5K' })).toBeDisabled();
        expect(screen.getByLabelText<HTMLInputElement>('Minutes').value).toBe(
            '45',
        );
        expect(
            screen.getByLabelText<HTMLInputElement>('Name (optional)').value,
        ).toBe('Typed name');
        expect(screen.getByLabelText<HTMLInputElement>('Race day').value).toBe(
            '2026-12-06',
        );
    });

    it('keeps the typed values when "update this race" is chosen mid-reload', () => {
        const { rerender } = render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={PROJECTION}
                onSaved={() => {}}
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'add a new race' }));
        fireEvent.change(screen.getByLabelText('Name (optional)'), {
            target: { value: 'Typed name' },
        });

        rerender(
            <RaceGoalForm
                hasRace
                race={null}
                projection={null}
                onSaved={() => {}}
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'update this race' }),
        );

        expect(
            screen.getByLabelText<HTMLInputElement>('Name (optional)').value,
        ).toBe('Typed name');
    });

    it('shows a demo visitor the race demo-blocked modal instead of saving', async () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) } });
        render(
            <RaceGoalForm
                hasRace
                race={RACE}
                projection={null}
                onSaved={() => {}}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'update race' }));

        expect(router.post).not.toHaveBeenCalled();
        expect(
            await screen.findByText(RACE_DEMO_BLOCKED.title),
        ).toBeInTheDocument();
        expect(screen.getByText(RACE_DEMO_BLOCKED.body)).toBeInTheDocument();
    });
});
