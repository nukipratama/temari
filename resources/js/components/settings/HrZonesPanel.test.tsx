import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';

import { type ZoneValues } from '@/lib/settingsDraft';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import HrZonesPanel, {
    type HrZonesPayload,
    ZONES_DEMO_BLOCKED,
    zonesSummary,
    zoneValues,
} from './HrZonesPanel';

preloadIslands(nudgeDialog);

const DEFAULT_BOUNDS = { Z1: 116, Z2: 138, Z3: 154, Z4: 168, Z5: 176 };

const DEFAULT_PROFILE = {
    max_hr: 180,
    resting_hr: 55,
    hr_zones: {
        Z1: { lo: DEFAULT_BOUNDS.Z1, hi: DEFAULT_BOUNDS.Z2 },
        Z2: { lo: DEFAULT_BOUNDS.Z2, hi: DEFAULT_BOUNDS.Z3 },
        Z3: { lo: DEFAULT_BOUNDS.Z3, hi: DEFAULT_BOUNDS.Z4 },
        Z4: { lo: DEFAULT_BOUNDS.Z4, hi: DEFAULT_BOUNDS.Z5 },
        Z5: { lo: DEFAULT_BOUNDS.Z5, hi: 999 },
    },
    optimal_cadence_spm: 170,
};

const DEFAULT_PAYLOAD: HrZonesPayload = {
    profile: DEFAULT_PROFILE,
    source: 'default',
    stravaSyncedLabel: null,
    canSyncFromStrava: false,
};

const onChange = vi.fn();
const onReplaced = vi.fn();

function Panel({ hrZones }: { hrZones: HrZonesPayload }) {
    const [value, setValue] = useState<ZoneValues>(() => zoneValues(hrZones));

    return (
        <HrZonesPanel
            hrZones={hrZones}
            value={value}
            onChange={(next) => {
                onChange(next);
                setValue(next);
            }}
            onReplaced={onReplaced}
        />
    );
}

beforeEach(() => {
    setMockPage({ errors: {} });
    onChange.mockReset();
    onReplaced.mockReset();
});

describe('zonesSummary', () => {
    it.each([
        ['default', 'max 180 · estimated'],
        ['observed', 'max 180 · estimated'],
        ['strava', 'max 180 · zones from Strava'],
        ['manual', 'max 180 · set by you'],
    ] as const)('says where %s zones came from', (source, summary) => {
        expect(zonesSummary({ ...DEFAULT_PAYLOAD, source })).toBe(summary);
    });
});

describe('HrZonesPanel', () => {
    it.each([
        ['default', /estimated from a default max HR\. enter a max HR/],
        [
            'observed',
            /estimated from your highest recorded heart rate\. enter a max HR/,
        ],
        ['strava', 'synced from Strava, last on 21 dec.'],
        ['manual', "you've set your own zones."],
    ] as const)('explains %s zones', (source, copy) => {
        render(
            <Panel
                hrZones={{
                    ...DEFAULT_PAYLOAD,
                    source,
                    stravaSyncedLabel: '21 Dec',
                }}
            />,
        );

        expect(screen.getByText(copy)).toBeInTheDocument();
    });

    it('draws one bound per zone, never a second upper-bound field', () => {
        render(<Panel hrZones={DEFAULT_PAYLOAD} />);

        for (const key of ['Z1', 'Z2', 'Z3', 'Z4', 'Z5']) {
            expect(screen.getByTestId(`zone-${key}-lo`)).toBeInTheDocument();
            expect(
                screen.queryByTestId(`zone-${key}-hi`),
            ).not.toBeInTheDocument();
        }
    });

    it('sets max and resting four across on a wide screen', () => {
        const { container } = render(<Panel hrZones={DEFAULT_PAYLOAD} />);

        expect(
            container.querySelector(String.raw`.min-\[900px\]\:grid-cols-4`),
        ).toContainElement(screen.getByLabelText('max HR'));
    });

    it('works the zones out from max and resting only when asked', () => {
        render(<Panel hrZones={DEFAULT_PAYLOAD} />);

        fireEvent.change(screen.getByLabelText('max HR'), {
            target: { value: '200' },
        });
        expect(screen.getByTestId('zone-Z1-lo')).toHaveValue(DEFAULT_BOUNDS.Z1);

        fireEvent.click(
            screen.getByRole('button', {
                name: 'work them out from max and resting',
            }),
        );

        expect(onChange).toHaveBeenLastCalledWith({
            max_hr: 200,
            resting_hr: 55,
            bounds: { Z1: 126, Z2: 151, Z3: 170, Z4: 186, Z5: 195 },
        });
    });

    it('hands over resting HR and each bound on its own', () => {
        render(<Panel hrZones={DEFAULT_PAYLOAD} />);

        fireEvent.change(screen.getByLabelText('resting HR'), {
            target: { value: '50' },
        });
        fireEvent.change(screen.getByTestId('zone-Z2-lo'), {
            target: { value: '145' },
        });

        expect(onChange).toHaveBeenLastCalledWith({
            max_hr: 180,
            resting_hr: 50,
            bounds: { ...DEFAULT_BOUNDS, Z2: 145 },
        });
    });

    it('says the range beside a number outside it, and will not work zones out from it', () => {
        render(<Panel hrZones={DEFAULT_PAYLOAD} />);

        fireEvent.change(screen.getByLabelText('max HR'), {
            target: { value: '' },
        });

        expect(screen.getByLabelText('max HR')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
        expect(screen.getByRole('alert')).toHaveTextContent(
            'needs to be 120 to 220',
        );
        expect(
            screen.getByRole('button', {
                name: 'work them out from max and resting',
            }),
        ).toBeDisabled();
    });

    it('marks a zone that does not start above the one before', () => {
        render(<Panel hrZones={DEFAULT_PAYLOAD} />);

        fireEvent.change(screen.getByTestId('zone-Z3-lo'), {
            target: { value: '130' },
        });

        expect(screen.getByTestId('zone-Z3-lo')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
        expect(screen.getByTestId('zone-Z2-lo')).not.toHaveAttribute(
            'aria-invalid',
        );
        expect(screen.getByRole('alert')).toHaveTextContent(
            /has to start above the one before it/,
        );
    });

    it('offers a reset only once the zones are not the default', () => {
        const { rerender } = render(<Panel hrZones={DEFAULT_PAYLOAD} />);
        expect(
            screen.queryByRole('button', { name: /reset to default/ }),
        ).not.toBeInTheDocument();

        rerender(<Panel hrZones={{ ...DEFAULT_PAYLOAD, source: 'manual' }} />);
        expect(
            screen.getByRole('button', { name: /reset to default/ }),
        ).toBeInTheDocument();
    });

    it('only shows resync from Strava when canSyncFromStrava is true and the source is manual', () => {
        render(
            <Panel
                hrZones={{
                    ...DEFAULT_PAYLOAD,
                    source: 'manual',
                    canSyncFromStrava: true,
                }}
            />,
        );
        expect(
            screen.getByRole('button', { name: /resync from Strava/ }),
        ).toBeInTheDocument();
    });

    it('asks before resyncing over manual zones, and cancel sends nothing', async () => {
        vi.mocked(router.post).mockReset();

        render(
            <Panel
                hrZones={{
                    ...DEFAULT_PAYLOAD,
                    source: 'manual',
                    canSyncFromStrava: true,
                }}
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: /resync from Strava/ }),
        );

        expect(
            await screen.findByRole('dialog', {
                name: 'use your Strava zones?',
            }),
        ).toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'not now' }));
        expect(router.post).not.toHaveBeenCalled();
    });

    it('resyncs from Strava once on confirm and reloads just the hrZones prop', async () => {
        vi.mocked(router.post).mockReset();
        vi.mocked(router.reload).mockReset();

        render(
            <Panel
                hrZones={{
                    ...DEFAULT_PAYLOAD,
                    source: 'manual',
                    canSyncFromStrava: true,
                }}
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: /resync from Strava/ }),
        );
        const dialog = await screen.findByRole('dialog', {
            name: 'use your Strava zones?',
        });
        fireEvent.click(
            within(dialog).getByRole('button', { name: 'resync from Strava' }),
        );

        expect(router.post).toHaveBeenCalledOnce();
        expect(router.post).toHaveBeenCalledWith(
            '/settings/zones/resync-strava',
            {},
            expect.objectContaining({
                onSuccess: expect.any(Function) as unknown,
            }),
        );

        const [, , options] = vi.mocked(router).post.mock.calls[0] as [
            string,
            unknown,
            { onSuccess?: (page: { props: object }) => void },
        ];
        vi.mocked(router.reload).mockReset();
        act(() =>
            options.onSuccess?.({ props: { flash: { info: 'paused' } } }),
        );
        expect(onReplaced).not.toHaveBeenCalled();
        expect(router.reload).not.toHaveBeenCalled();

        act(() => options.onSuccess?.({ props: { flash: { info: null } } }));
        expect(onReplaced).toHaveBeenCalledOnce();
        expect(router.reload).toHaveBeenCalledWith({ only: ['hrZones'] });
    });

    it('shows a demo visitor the demo-blocked modal instead of resyncing from Strava', async () => {
        setMockPage({
            errors: {},
            auth: { user: makeUser({ is_demo: true }) },
        });
        vi.mocked(router.post).mockReset();

        render(
            <Panel
                hrZones={{
                    ...DEFAULT_PAYLOAD,
                    source: 'manual',
                    canSyncFromStrava: true,
                }}
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: /resync from Strava/ }),
        );

        expect(
            await screen.findByText(ZONES_DEMO_BLOCKED.title),
        ).toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('asks before resetting to default, and cancel sends nothing', async () => {
        vi.mocked(router.delete).mockReset();

        render(<Panel hrZones={{ ...DEFAULT_PAYLOAD, source: 'manual' }} />);
        fireEvent.click(
            screen.getByRole('button', { name: /reset to default/ }),
        );

        expect(
            await screen.findByRole('dialog', { name: 'reset your zones?' }),
        ).toBeInTheDocument();
        expect(router.delete).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'not now' }));
        expect(router.delete).not.toHaveBeenCalled();
    });

    it('deletes once on confirm and reloads just the hrZones prop', async () => {
        vi.mocked(router.delete).mockReset();
        vi.mocked(router.reload).mockReset();

        render(<Panel hrZones={{ ...DEFAULT_PAYLOAD, source: 'manual' }} />);
        fireEvent.click(
            screen.getByRole('button', { name: /reset to default/ }),
        );
        fireEvent.click(
            await screen.findByRole('button', { name: 'reset zones' }),
        );

        expect(router.delete).toHaveBeenCalledOnce();
        expect(router.delete).toHaveBeenCalledWith(
            '/settings/zones',
            expect.objectContaining({
                onSuccess: expect.any(Function) as unknown,
            }),
        );

        // Simulate the server round-trip completing.
        const [, options] = vi.mocked(router).delete.mock.calls[0] as [
            string,
            { onSuccess?: () => void },
        ];
        options.onSuccess?.();

        expect(onReplaced).toHaveBeenCalledOnce();
        expect(router.reload).toHaveBeenCalledWith({ only: ['hrZones'] });
    });
});
