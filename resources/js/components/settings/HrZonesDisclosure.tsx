import { router, usePage } from '@inertiajs/react';
import {
    ChevronDown,
    CircleCheck,
    HeartPulse,
    LoaderCircle,
    RefreshCw,
    RotateCcw,
} from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import StravaAction from '@/components/StravaAction';
import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import Eyebrow from '@/components/ui/Eyebrow';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import { useExitTransition } from '@/hooks/useExitTransition';
import { usePendingPost } from '@/hooks/usePendingPost';
import { HR_ZONE_LABELS } from '@/lib/chartTokens';
import { cn } from '@/lib/cn';

const SAVED_FLASH_MS = 2000;
const NOTICE_EXIT_MS = 320;

export const ZONES_DEMO_BLOCKED = {
    title: 'heart-rate zones stay put in the demo',
    body: "this is the shared demo, so its zones stay the same for everyone. connect your own Strava and i'll read your zones from it.",
} as const;

const ZONE_KEYS = ['Z1', 'Z2', 'Z3', 'Z4', 'Z5'] as const;
type ZoneKey = (typeof ZONE_KEYS)[number];

/**
 * Karvonen %HRR breakpoints, mirrored from {@link UpdateHrZonesRequest} so the
 * "auto-calculate" result matches the server derivation byte for byte.
 */
const ZONE_BREAKPOINTS: Record<ZoneKey, number> = {
    Z1: 0.488,
    Z2: 0.664,
    Z3: 0.792,
    Z4: 0.904,
    Z5: 0.968,
};
const Z5_SENTINEL_HI = 999;

type ZoneSource = 'default' | 'observed' | 'strava' | 'manual';

interface Zone {
    lo: number;
    hi: number;
}

type HrZones = Record<ZoneKey, Zone>;

interface HrProfile {
    max_hr: number;
    resting_hr: number;
    hr_zones: HrZones;
    optimal_cadence_spm: number;
}

export interface HrZonesPayload {
    profile: HrProfile;
    source: ZoneSource;
    stravaSyncedLabel: string | null;
    canSyncFromStrava: boolean;
}

type ZoneBounds = Record<ZoneKey, number>;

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

/**
 * Widen the five lower bounds back into the `{lo, hi}` pairs the API takes.
 * Each zone's upper bound is the next zone's lower bound by definition — the
 * server enforces exactly that — and Z5 gets the open-ended sentinel.
 */
function toZonePairs(bounds: ZoneBounds): Array<Record<string, number>> {
    return ZONE_KEYS.map((key, index) => {
        const next = ZONE_KEYS[index + 1];
        return {
            lo: bounds[key],
            hi: next === undefined ? Z5_SENTINEL_HI : bounds[next],
        };
    });
}

function boundsFromProfile(zones: HrZones): ZoneBounds {
    const bounds = {} as ZoneBounds;
    ZONE_KEYS.forEach((key) => {
        bounds[key] = zones[key].lo;
    });
    return bounds;
}

/** Zones without a measured max or synced bands are estimates. */
function zonesEstimated(source: ZoneSource): boolean {
    return source === 'default' || source === 'observed';
}

function collapsedCopy(hrZones: HrZonesPayload): string {
    if (hrZones.source === 'strava') {
        return hrZones.stravaSyncedLabel
            ? `synced from Strava · last synced ${hrZones.stravaSyncedLabel}`
            : 'synced from Strava';
    }
    if (hrZones.source === 'manual') {
        return "you've set your own zones";
    }
    return hrZones.source === 'observed'
        ? 'estimated from your highest recorded heart rate'
        : 'estimated from a default max HR';
}

/**
 * A zone error the server reports on `zones.N.hi` is really a complaint about
 * the *next* zone's lower bound now that `hi` is derived rather than entered,
 * so it highlights zone N+1's field.
 */
function invalidBoundKeys(errors: Record<string, string>): Set<ZoneKey> {
    const invalid = new Set<ZoneKey>();
    Object.keys(errors).forEach((field) => {
        const match = /^zones\.(\d+)\.(lo|hi)$/.exec(field);
        if (!match) {
            return;
        }
        const index = Number(match[1]) + (match[2] === 'hi' ? 1 : 0);
        const key = ZONE_KEYS[index];
        if (key !== undefined) {
            invalid.add(key);
        }
    });
    return invalid;
}

/**
 * Inline HR-zone editing, on the prototype's shape: a collapsed-by-default
 * disclosure holding max/resting HR, an auto-calculate, and one bound per
 * zone.
 */
export default function HrZonesDisclosure({
    hrZones,
}: Readonly<{ hrZones: HrZonesPayload }>) {
    const [open, setOpen] = useState(false);
    const { profile, source, canSyncFromStrava } = hrZones;

    const [maxHr, setMaxHr] = useState<number>(profile.max_hr);
    const [restingHr, setRestingHr] = useState<number>(profile.resting_hr);
    const [bounds, setBounds] = useState<ZoneBounds>(() =>
        boundsFromProfile(profile.hr_zones),
    );

    const [seededFrom, setSeededFrom] = useState(profile);
    if (seededFrom !== profile) {
        setSeededFrom(profile);
        setMaxHr(profile.max_hr);
        setRestingHr(profile.resting_hr);
        setBounds(boundsFromProfile(profile.hr_zones));
    }

    const savedBounds = boundsFromProfile(profile.hr_zones);
    const isDirty =
        maxHr !== profile.max_hr ||
        restingHr !== profile.resting_hr ||
        ZONE_KEYS.some((key) => bounds[key] !== savedBounds[key]);

    const pageProps = usePage<{ errors?: Record<string, string> }>().props;
    const errors = pageProps.errors ?? {};
    const invalidBounds = invalidBoundKeys(errors);
    const hasZoneError = invalidBounds.size > 0;
    const zoneErrorNotice = useExitTransition(hasZoneError, NOTICE_EXIT_MS);
    const zonesErrorId = useId();
    const [processing, setProcessing] = useState(false);
    const [justSaved, setJustSaved] = useState(false);
    const savedNotice = useExitTransition(justSaved, NOTICE_EXIT_MS);
    const savedFlashTimeoutRef = useRef<number | null>(null);

    useEffect(() => {
        return () => {
            if (savedFlashTimeoutRef.current !== null) {
                window.clearTimeout(savedFlashTimeoutRef.current);
            }
        };
    }, []);

    const applyDerived = () => {
        setBounds(deriveBounds(maxHr, restingHr));
    };

    const editBound = (key: ZoneKey, value: number) => {
        setBounds((prev) => ({ ...prev, [key]: value }));
    };

    const [confirming, setConfirming] = useState<'reset' | 'resync' | null>(
        null,
    );

    // Reset and resync change the zones server-side; a scoped reload of just
    // this prop re-seeds the form from the new profile without disturbing
    // whatever else is live on the rest of the Settings page.
    const resetToDefault = () => {
        setConfirming(null);
        router.delete('/settings/zones', {
            onSuccess: () => router.reload({ only: ['hrZones'] }),
        });
    };

    const [resyncing, resyncFromStrava] = usePendingPost(
        '/settings/zones/resync-strava',
        {
            onSuccess: () => router.reload({ only: ['hrZones'] }),
        },
    );

    const {
        open: demoBlocked,
        setOpen: setDemoBlocked,
        guard,
    } = useDemoGuard();

    const canShowResync = canSyncFromStrava && source === 'manual';
    const canShowReset = source !== 'default';

    const submit = () => {
        router.patch(
            '/settings/zones',
            {
                max_hr: maxHr,
                resting_hr: restingHr,
                zones: toZonePairs(bounds),
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => {
                    setJustSaved(true);
                    if (savedFlashTimeoutRef.current !== null) {
                        window.clearTimeout(savedFlashTimeoutRef.current);
                    }
                    savedFlashTimeoutRef.current = window.setTimeout(
                        () => setJustSaved(false),
                        SAVED_FLASH_MS,
                    );
                },
            },
        );
    };

    return (
        <div>
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                className="pressable focus-ring flex w-full items-center gap-2.5 p-4 text-left transition hover:bg-cream-deep/30"
            >
                <Icon
                    icon={HeartPulse}
                    width={19}
                    height={19}
                    className="shrink-0 text-icon-accent"
                    aria-hidden
                />
                <span className="min-w-0 flex-1">
                    <span className="block font-sans text-sm font-bold text-foreground">
                        heart-rate zones
                    </span>
                    <span className="mt-0.5 block font-sans text-xs text-text-3">
                        {collapsedCopy(hrZones)}
                    </span>
                </span>
                <Icon
                    icon={ChevronDown}
                    width={18}
                    height={18}
                    className={cn(
                        'shrink-0 text-text-3 transition-transform',
                        open && 'rotate-180',
                    )}
                    aria-hidden
                />
            </button>

            {open && (
                <div className="border-t border-border-strong px-4 pb-4">
                    {zonesEstimated(hrZones.source) && (
                        <p className="mt-3.5 font-sans text-xs leading-relaxed text-text-2">
                            enter a max HR from a race or hard test, or sync
                            your Strava zones, to replace the estimate.
                        </p>
                    )}
                    <div className="mt-3.5 grid grid-cols-2 gap-2.5 min-[900px]:grid-cols-4">
                        <NumberField
                            label="Max HR"
                            value={maxHr}
                            error={errors.max_hr}
                            onChange={setMaxHr}
                        />
                        <NumberField
                            label="Resting HR"
                            value={restingHr}
                            error={errors.resting_hr}
                            onChange={setRestingHr}
                        />
                    </div>

                    <div className="mt-2.5">
                        <PillButton
                            tone="ghost"
                            size="sm"
                            onClick={applyDerived}
                        >
                            auto-calculate
                        </PillButton>
                    </div>

                    <div className="mt-3.5 mb-1">
                        {ZONE_KEYS.map((key) => (
                            <div
                                key={key}
                                className="flex items-center justify-between gap-2.5 py-1.5"
                            >
                                <Eyebrow
                                    kind="caption"
                                    as="span"
                                    token="micro"
                                    tone="ink-2"
                                    className="min-w-0 flex-1 truncate"
                                >
                                    {HR_ZONE_LABELS[key]}
                                </Eyebrow>
                                <BoundInput
                                    label={`${HR_ZONE_LABELS[key]} lower bound`}
                                    testId={`zone-${key}-lo`}
                                    value={bounds[key]}
                                    invalid={invalidBounds.has(key)}
                                    describedBy={
                                        hasZoneError ? zonesErrorId : undefined
                                    }
                                    onChange={(v) => editBound(key, v)}
                                />
                            </div>
                        ))}
                    </div>

                    {zoneErrorNotice.rendered && (
                        <p
                            id={zonesErrorId}
                            role="alert"
                            data-closing={
                                zoneErrorNotice.closing ? '' : undefined
                            }
                            className="reveal mb-2.5 rounded-lg border border-ember/30 bg-ember/[0.08] px-3 py-2 font-sans text-xs text-ember-ink"
                        >
                            each zone has to start above the one before it, and
                            Z1 no lower than your resting HR.
                        </p>
                    )}

                    <div className="mt-2.5 flex gap-2">
                        <PillButton
                            tone="horizon"
                            size="sm"
                            className="flex-1 justify-center"
                            onClick={submit}
                            disabled={processing || !isDirty}
                        >
                            save zones
                        </PillButton>
                        {canShowReset && (
                            <PillButton
                                tone="ghost"
                                size="sm"
                                className="flex-1 justify-center"
                                onClick={() => setConfirming('reset')}
                            >
                                reset to default
                            </PillButton>
                        )}
                    </div>

                    {canShowResync && (
                        <div className="mt-1">
                            <StravaAction>
                                <PillButton
                                    tone="outline"
                                    size="sm"
                                    className="w-full justify-center"
                                    onClick={() =>
                                        guard(() => setConfirming('resync'))
                                    }
                                    disabled={resyncing}
                                >
                                    <Icon
                                        icon={
                                            resyncing ? LoaderCircle : RefreshCw
                                        }
                                        width={14}
                                        height={14}
                                        className={
                                            resyncing
                                                ? 'animate-spin'
                                                : undefined
                                        }
                                        aria-hidden
                                    />
                                    {resyncing
                                        ? 'syncing…'
                                        : 'resync from Strava'}
                                </PillButton>
                                <DemoBlockedModal
                                    open={demoBlocked}
                                    onClose={() => setDemoBlocked(false)}
                                    {...ZONES_DEMO_BLOCKED}
                                />
                            </StravaAction>
                        </div>
                    )}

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

                    {savedNotice.rendered && (
                        <span
                            role="status"
                            data-closing={savedNotice.closing ? '' : undefined}
                            className="reveal mt-2.5 inline-flex items-center gap-1.5 text-sm font-semibold text-leaf-ink"
                        >
                            <Icon
                                icon={CircleCheck}
                                width={16}
                                height={16}
                                aria-hidden
                            />
                            saved
                        </span>
                    )}
                </div>
            )}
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
            <Eyebrow
                kind="caption"
                as="span"
                token="micro"
                tone="ink-3"
                className="block"
            >
                {label}
            </Eyebrow>
            <input
                type="number"
                inputMode="numeric"
                aria-label={label}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? errorId : undefined}
                value={Number.isNaN(value) ? '' : value}
                onChange={(e) => onChange(Number.parseInt(e.target.value, 10))}
                className={cn(
                    'focus-ring mt-1 block w-full rounded-lg border bg-muted px-2.5 py-2 font-mono text-sm font-bold tabular-nums text-foreground motion-safe:transition-colors motion-safe:duration-150 focus:border-horizon',
                    error ? 'border-ember-deep' : 'border-border-strong',
                )}
            />
            {error && (
                <span
                    id={errorId}
                    role="alert"
                    className="mt-1 block font-sans text-xs text-ember-ink"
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
                'focus-ring w-22 rounded-lg border bg-muted px-2.5 py-2 text-center font-mono text-sm font-bold tabular-nums text-foreground motion-safe:transition-colors motion-safe:duration-150 focus:border-horizon',
                invalid ? 'border-ember-deep' : 'border-border-strong',
            )}
        />
    );
}
