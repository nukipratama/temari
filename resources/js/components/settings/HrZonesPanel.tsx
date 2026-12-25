import { router } from '@inertiajs/react';
import { LoaderCircle, RefreshCw, RotateCcw } from 'lucide-react';
import { useId, useState } from 'react';

import type { SharedProps } from '@/types/inertia';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import StravaAction from '@/components/StravaAction';
import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import { usePendingPost } from '@/hooks/usePendingPost';
import { HR_ZONE_LABELS } from '@/lib/chartTokens';
import { cn } from '@/lib/cn';
import {
    ZONE_KEYS,
    type ZoneBounds,
    type ZoneKey,
    zoneProblems,
    type ZoneValues,
} from '@/lib/settingsDraft';

export const ZONES_DEMO_BLOCKED = {
    title: 'heart-rate zones stay put in the demo',
    body: "this is the shared demo, so its zones stay the same for everyone. connect your own Strava and i'll read your zones from it.",
} as const;

/**
 * Karvonen %HRR breakpoints, mirrored from the server so zones worked out from
 * max and resting match its derivation.
 */
const ZONE_BREAKPOINTS: Record<ZoneKey, number> = {
    Z1: 0.488,
    Z2: 0.664,
    Z3: 0.792,
    Z4: 0.904,
    Z5: 0.968,
};

type ZoneSource = 'default' | 'observed' | 'strava' | 'manual';

export interface HrZonesPayload {
    profile: {
        max_hr: number;
        resting_hr: number;
        hr_zones: Record<ZoneKey, { lo: number; hi: number }>;
        optimal_cadence_spm: number;
    };
    source: ZoneSource;
    stravaSyncedLabel: string | null;
    canSyncFromStrava: boolean;
}

/**
 * Derive Z1-Z5 lower bounds from max/resting HR. Each is
 * `round(resting + pct * (max - resting))`.
 */
function deriveBounds(maxHr: number, restingHr: number): ZoneBounds {
    const reserve = maxHr - restingHr;
    const bounds = {} as ZoneBounds;
    ZONE_KEYS.forEach((key) => {
        bounds[key] = Math.round(restingHr + ZONE_BREAKPOINTS[key] * reserve);
    });
    return bounds;
}

export function zoneValues({ profile }: HrZonesPayload): ZoneValues {
    const bounds = {} as ZoneBounds;
    ZONE_KEYS.forEach((key) => {
        bounds[key] = profile.hr_zones[key].lo;
    });

    return {
        max_hr: profile.max_hr,
        resting_hr: profile.resting_hr,
        bounds,
    };
}

const SOURCE_SUMMARY: Record<ZoneSource, string> = {
    default: 'estimated',
    observed: 'estimated',
    strava: 'zones from Strava',
    manual: 'set by you',
};

/** The row's one line: the max the zones hang off, and where they came from. */
export function zonesSummary({ profile, source }: HrZonesPayload): string {
    return `max ${profile.max_hr} · ${SOURCE_SUMMARY[source]}`;
}

/** Zones without a measured max or synced bands are estimates. */
function sourceCopy({ source, stravaSyncedLabel }: HrZonesPayload): string {
    if (source === 'strava') {
        return stravaSyncedLabel === null
            ? 'synced from Strava.'
            : `synced from Strava, last on ${stravaSyncedLabel.toLowerCase()}.`;
    }
    if (source === 'manual') {
        return "you've set your own zones.";
    }

    return `estimated from ${
        source === 'observed'
            ? 'your highest recorded heart rate'
            : 'a default max HR'
    }. enter a max HR from a race or hard test, or sync your Strava zones, to replace the estimate.`;
}

/** Max and resting HR, one lower bound per zone, and the two actions that replace them all. */
export default function HrZonesPanel({
    hrZones,
    value,
    onChange,
    onReplaced,
}: Readonly<{
    hrZones: HrZonesPayload;
    value: ZoneValues;
    onChange: (value: ZoneValues) => void;
    /** The server swapped the saved zones, so unsaved edits to the old ones are void. */
    onReplaced: () => void;
}>) {
    const { source, canSyncFromStrava } = hrZones;
    const problems = zoneProblems(value);
    const boundsErrorId = useId();
    const [confirming, setConfirming] = useState<'reset' | 'resync' | null>(
        null,
    );

    const replaced = () => {
        onReplaced();
        router.reload({ only: ['hrZones'] });
    };

    const resetToDefault = () => {
        setConfirming(null);
        router.delete('/settings/zones', {
            preserveScroll: true,
            onSuccess: replaced,
        });
    };

    const [resyncing, resyncFromStrava] = usePendingPost(
        '/settings/zones/resync-strava',
        {
            preserveScroll: true,
            onSuccess: ({ props }) => {
                if (!(props as Partial<SharedProps>).flash?.info) {
                    replaced();
                }
            },
        },
    );

    const {
        open: demoBlocked,
        setOpen: setDemoBlocked,
        guard,
    } = useDemoGuard();

    return (
        <div className="flex flex-col gap-5">
            <p className="type-body text-text-2">{sourceCopy(hrZones)}</p>

            <div className="grid grid-cols-2 gap-3 min-[900px]:grid-cols-4">
                <NumberField
                    label="max HR"
                    value={value.max_hr}
                    error={problems.max_hr}
                    onChange={(max_hr) => onChange({ ...value, max_hr })}
                />
                <NumberField
                    label="resting HR"
                    value={value.resting_hr}
                    error={problems.resting_hr}
                    onChange={(resting_hr) =>
                        onChange({ ...value, resting_hr })
                    }
                />
            </div>

            <section>
                <h4 className="type-label mb-1 text-text-2">
                    each zone starts at
                </h4>
                {ZONE_KEYS.map((key) => (
                    <div
                        key={key}
                        className="flex items-center justify-between gap-2.5 py-1.5"
                    >
                        <span className="type-body min-w-0 flex-1">
                            {HR_ZONE_LABELS[key]}
                        </span>
                        <BoundInput
                            label={`${HR_ZONE_LABELS[key]} lower bound`}
                            testId={`zone-${key}-lo`}
                            value={value.bounds[key]}
                            invalid={problems.badBounds.includes(key)}
                            describedBy={
                                problems.bounds ? boundsErrorId : undefined
                            }
                            onChange={(bound) =>
                                onChange({
                                    ...value,
                                    bounds: { ...value.bounds, [key]: bound },
                                })
                            }
                        />
                    </div>
                ))}
                {problems.bounds && (
                    <p
                        id={boundsErrorId}
                        role="alert"
                        className="type-label mt-1 text-ember-ink"
                    >
                        {problems.bounds}
                    </p>
                )}
            </section>

            <div className="flex flex-col gap-2 min-[900px]:flex-row min-[900px]:flex-wrap">
                <PillButton
                    tone="outline"
                    className="justify-center"
                    disabled={
                        problems.max_hr !== undefined ||
                        problems.resting_hr !== undefined
                    }
                    onClick={() =>
                        onChange({
                            ...value,
                            bounds: deriveBounds(
                                value.max_hr,
                                value.resting_hr,
                            ),
                        })
                    }
                >
                    work them out from max and resting
                </PillButton>
                {canSyncFromStrava && source === 'manual' && (
                    <StravaAction>
                        <PillButton
                            tone="outline"
                            className="w-full justify-center"
                            onClick={() => guard(() => setConfirming('resync'))}
                            disabled={resyncing}
                        >
                            <Icon
                                icon={resyncing ? LoaderCircle : RefreshCw}
                                width={14}
                                height={14}
                                className={
                                    resyncing ? 'animate-spin' : undefined
                                }
                                aria-hidden
                            />
                            {resyncing ? 'syncing…' : 'resync from Strava'}
                        </PillButton>
                        <DemoBlockedModal
                            open={demoBlocked}
                            onClose={() => setDemoBlocked(false)}
                            {...ZONES_DEMO_BLOCKED}
                        />
                    </StravaAction>
                )}
                {source !== 'default' && (
                    <PillButton
                        tone="ghost"
                        className="justify-center"
                        onClick={() => setConfirming('reset')}
                    >
                        reset to default
                    </PillButton>
                )}
            </div>

            <TemariNudgeModal
                open={confirming === 'reset'}
                onClose={() => setConfirming(null)}
                pose="concerned"
                title="reset your zones?"
                body="your max HR, resting HR and zones are cleared, and i'll go back to estimating them."
                primaryLabel="reset zones"
                primaryIcon={RotateCcw}
                primaryTone="danger"
                onPrimary={resetToDefault}
            />
            <TemariNudgeModal
                open={confirming === 'resync'}
                onClose={() => setConfirming(null)}
                title="use your Strava zones?"
                body="your Strava zones replace the bounds you set here."
                primaryLabel="resync from Strava"
                primaryIcon={RefreshCw}
                onPrimary={() => {
                    setConfirming(null);
                    resyncFromStrava();
                }}
            />
        </div>
    );
}

interface NumberFieldProps {
    label: string;
    value: number;
    error?: string;
    onChange: (value: number) => void;
}

function NumberField({
    label,
    value,
    error,
    onChange,
}: Readonly<NumberFieldProps>) {
    const errorId = useId();
    return (
        <label className="block">
            <span className="type-label block text-text-2">{label}</span>
            <input
                type="number"
                inputMode="numeric"
                aria-label={label}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? errorId : undefined}
                value={Number.isNaN(value) ? '' : value}
                onChange={(e) => onChange(Number.parseInt(e.target.value, 10))}
                className={cn(
                    'focus-ring mt-1 block w-full rounded-lg border bg-muted type-body min-h-11 px-3 py-2 font-bold text-foreground motion-safe:transition-colors motion-safe:duration-150 focus:border-horizon',
                    error ? 'border-ember-deep' : 'border-border-strong',
                )}
            />
            {error && (
                <span
                    id={errorId}
                    role="alert"
                    className="type-label mt-1 block text-ember-ink"
                >
                    {error}
                </span>
            )}
        </label>
    );
}

interface BoundInputProps {
    label: string;
    testId: string;
    value: number;
    invalid?: boolean;
    describedBy?: string;
    onChange: (value: number) => void;
}

function BoundInput({
    label,
    testId,
    value,
    invalid,
    describedBy,
    onChange,
}: Readonly<BoundInputProps>) {
    return (
        <input
            type="number"
            inputMode="numeric"
            aria-label={label}
            aria-invalid={invalid ? true : undefined}
            aria-describedby={describedBy}
            data-testid={testId}
            value={Number.isNaN(value) ? '' : value}
            onChange={(e) => onChange(Number.parseInt(e.target.value, 10))}
            className={cn(
                'focus-ring type-body min-h-11 w-22 rounded-lg border bg-muted px-2.5 py-2 text-center font-bold text-foreground motion-safe:transition-colors motion-safe:duration-150 focus:border-horizon',
                invalid ? 'border-ember-deep' : 'border-border-strong',
            )}
        />
    );
}
