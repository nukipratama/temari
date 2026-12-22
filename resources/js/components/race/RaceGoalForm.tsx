import { router } from '@inertiajs/react';
import { CircleAlert, RefreshCw } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';

import type { RaceProjection } from '@/types/inertia';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import DateField from '@/components/ui/DateField';
import DurationFields, {
    durationFromSec,
    durationSec,
} from '@/components/ui/DurationFields';
import Eyebrow from '@/components/ui/Eyebrow';
import FieldError from '@/components/ui/FieldError';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import { useSharedProps } from '@/hooks/useSharedProps';
import { cn } from '@/lib/cn';
import { useTodayIso } from '@/lib/pace';
import {
    ambitiousGoalWarning,
    earliestRaceDate,
    goalTimeError,
    impossiblePaceWarning,
    RACE_DEMO_BLOCKED,
} from '@/lib/raceGoal';
import { inputVariants } from '@/lib/variants';

type RaceIntent = 'update' | 'new';

const RACE_INTENTS: { value: RaceIntent; label: string }[] = [
    { value: 'update', label: 'update this race' },
    { value: 'new', label: 'add a new race' },
];

/** What an offer on the page fills in over the saved race; with neither, it asks for a race day. */
export interface RacePrefill {
    race_date?: string;
    goal_time_sec?: number;
}

interface RaceGoalFormProps {
    hasRace: boolean;
    race: {
        race_date: string;
        distance_m: number;
        goal_time_sec: number;
        name: string | null;
        ran?: boolean;
    } | null;
    projection: RaceProjection | null;
    prefill?: RacePrefill;
    onSaved: () => void;
    className?: string;
}

const DISTANCE_PRESETS = [
    { label: '5K', km: 5 },
    { label: '10K', km: 10 },
    { label: 'half', km: 21.1 },
    { label: 'marathon', km: 42.2 },
] as const;

const FIELD_LABEL = 'text-label-micro text-text-2';

/**
 * The prototype's `RaceGoalForm`. Every control the mockup leaves dead — the
 * name, the race day and the save trigger — is wired to `POST /race` here, and
 * the two warnings are derived rather than staged.
 */
export default function RaceGoalForm({
    hasRace,
    race,
    projection,
    prefill,
    onSaved,
    className,
}: Readonly<RaceGoalFormProps>) {
    const startsNew = race?.ran === true && prefill === undefined;
    const initial = startsNew ? null : race;
    const [raceDate, setRaceDate] = useState(
        prefill?.race_date ?? initial?.race_date ?? '',
    );
    const [distanceKm, setDistanceKm] = useState(
        initial ? initial.distance_m / 1_000 : 10,
    );
    const [time, setTime] = useState(() =>
        initial
            ? durationFromSec(prefill?.goal_time_sec ?? initial.goal_time_sec)
            : { hours: 0, minutes: 50, seconds: 0 },
    );
    const [name, setName] = useState(initial?.name ?? '');
    const [processing, setProcessing] = useState(false);
    const [intent, setIntent] = useState<RaceIntent>(
        startsNew ? 'new' : 'update',
    );
    const [confirming, setConfirming] = useState(false);
    const today = useTodayIso();
    const errors = useSharedProps().errors ?? {};
    const {
        open: demoBlocked,
        setOpen: setDemoBlocked,
        guard,
    } = useDemoGuard();

    const formRef = useRef<HTMLDivElement>(null);
    const raceDayRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (prefill === undefined) {
            return;
        }
        formRef.current?.scrollIntoView({ block: 'start' });
        const asksForRaceDay =
            prefill.race_date === undefined &&
            prefill.goal_time_sec === undefined;
        const target = asksForRaceDay
            ? raceDayRef.current?.querySelector('input')
            : formRef.current;
        target?.focus({ preventScroll: true });
    }, [prefill]);

    const updating = hasRace && intent === 'update';

    const chooseIntent = (next: RaceIntent) => {
        setIntent(next);
        if (next === 'update' && race === null) {
            return;
        }

        const source = next === 'update' ? race : null;
        setRaceDate(source?.race_date ?? '');
        setDistanceKm(source ? source.distance_m / 1_000 : 10);
        setTime(
            source
                ? durationFromSec(source.goal_time_sec)
                : { hours: 0, minutes: 50, seconds: 0 },
        );
        setName(source?.name ?? '');
    };

    const goalTimeSec = durationSec(time);
    const goalTimeIssue = goalTimeError(goalTimeSec);
    // `projection` is always computed server-side from the saved race's own
    // distance, never the form's live distance state - so that's the only
    // distance a client-side warning can compare the form against.
    const projectionForWarning =
        race && projection
            ? {
                  distanceKm: race.distance_m / 1_000,
                  lowSec: projection.low_sec,
                  highSec: projection.high_sec,
              }
            : null;
    const goalTimeWarning =
        impossiblePaceWarning(distanceKm, goalTimeSec) ??
        ambitiousGoalWarning(distanceKm, goalTimeSec, projectionForWarning);

    // Mirrors RaceController::store, which rebuilds the plan only for a new
    // race or a changed date or goal time.
    const rebuildsPlan =
        !updating ||
        raceDate !== race?.race_date ||
        goalTimeSec !== race.goal_time_sec;

    const save = () => {
        setConfirming(false);
        router.post(
            '/race',
            {
                race_date: raceDate,
                distance_m: Math.round(distanceKm * 1_000),
                goal_time_sec: goalTimeSec,
                name: name.trim() === '' ? null : name.trim(),
                ...(hasRace ? { intent } : {}),
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onSuccess: onSaved,
                onFinish: () => setProcessing(false),
            },
        );
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        guard(() => (rebuildsPlan ? setConfirming(true) : save()));
    };

    return (
        <div
            ref={formRef}
            tabIndex={-1}
            className={cn(
                'scroll-mt-4 border-t border-dashed border-border pt-4 outline-none',
                className,
            )}
        >
            <Eyebrow as="h2" token="micro" tone="ink-2">
                {hasRace ? 'Edit your race' : 'Set your race'}
            </Eyebrow>
            <form onSubmit={submit} className="mt-3.5 flex flex-col gap-3.5">
                {hasRace && (
                    <div>
                        <span id="race_intent_label" className={FIELD_LABEL}>
                            what are you changing?
                        </span>
                        <ToggleGroup
                            value={intent}
                            onValueChange={chooseIntent}
                            aria-labelledby="race_intent_label"
                            className="mt-1.5"
                        >
                            {RACE_INTENTS.map((option) => (
                                <ToggleGroupItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </ToggleGroupItem>
                            ))}
                        </ToggleGroup>
                        <FieldError message={errors.intent} />
                    </div>
                )}
                <div>
                    <label htmlFor="race_name" className={FIELD_LABEL}>
                        Name (optional)
                    </label>
                    <input
                        id="race_name"
                        type="text"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        maxLength={120}
                        placeholder="Jakarta Half 2026"
                        className={cn(inputVariants(), 'mt-1.5')}
                    />
                    <FieldError message={errors.name} />
                </div>
                <div ref={raceDayRef}>
                    <label htmlFor="race_date" className={FIELD_LABEL}>
                        Race day
                    </label>
                    <DateField
                        id="race_date"
                        required
                        min={earliestRaceDate(today)}
                        value={raceDate}
                        onChange={setRaceDate}
                        className="mt-1.5"
                    />
                    <FieldError message={errors.race_date} />
                </div>

                <div>
                    <span id="race_distance_label" className={FIELD_LABEL}>
                        Distance
                    </span>
                    <ToggleGroup
                        value={String(distanceKm)}
                        onValueChange={(km) => setDistanceKm(Number(km))}
                        disabled={updating}
                        aria-labelledby="race_distance_label"
                        className="mt-1.5"
                    >
                        {DISTANCE_PRESETS.map((preset) => (
                            <ToggleGroupItem
                                key={preset.label}
                                value={String(preset.km)}
                            >
                                {preset.label}
                            </ToggleGroupItem>
                        ))}
                    </ToggleGroup>
                    <div className="mt-1.5 flex items-center gap-1.5">
                        <span className={FIELD_LABEL}>Custom</span>
                        <input
                            type="number"
                            min={1}
                            max={300}
                            step={0.1}
                            required
                            disabled={updating}
                            value={distanceKm}
                            onChange={(e) =>
                                setDistanceKm(Number(e.target.value))
                            }
                            aria-label="Custom distance in kilometers"
                            className={cn(
                                inputVariants({ size: 'sm' }),
                                'w-20',
                            )}
                        />
                        <span className={FIELD_LABEL}>km</span>
                    </div>
                    {updating && (
                        <p className="mt-1.5 font-sans text-xs text-text-2">
                            a different distance is a different race. choose
                            &ldquo;add a new race&rdquo; to start one.
                        </p>
                    )}
                    <FieldError message={errors.distance_m} />
                </div>

                <div>
                    <span className={FIELD_LABEL}>Goal time</span>
                    <DurationFields
                        value={time}
                        onChange={setTime}
                        withSeconds
                        className="mt-1.5"
                    />
                    <FieldError
                        message={goalTimeIssue ?? errors.goal_time_sec}
                    />
                    {!goalTimeIssue && goalTimeWarning && (
                        <p
                            role="alert"
                            className="mt-2 flex items-start gap-1.5 rounded-sm bg-ember/8 px-2.5 py-2 font-sans text-xs leading-relaxed text-ember-ink"
                        >
                            <Icon
                                icon={CircleAlert}
                                width={14}
                                height={14}
                                className="mt-0.5 shrink-0"
                                aria-hidden
                            />
                            <span>{goalTimeWarning}</span>
                        </p>
                    )}
                </div>

                <PillButton
                    type="submit"
                    tone="horizon"
                    disabled={processing || goalTimeIssue !== null}
                    className="mt-0.5 w-full justify-center"
                >
                    {processing
                        ? 'saving…'
                        : hasRace
                          ? updating
                              ? 'update race'
                              : 'add race'
                          : 'set race'}
                </PillButton>
            </form>
            <TemariNudgeModal
                open={confirming}
                onClose={() => setConfirming(false)}
                title="save and replan?"
                body="i'll rebuild your upcoming sessions around this race. sessions you've moved, skipped or already run stay put."
                primaryLabel="save and replan"
                primaryIcon={RefreshCw}
                onPrimary={save}
            />
            <DemoBlockedModal
                open={demoBlocked}
                onClose={() => setDemoBlocked(false)}
                {...RACE_DEMO_BLOCKED}
            />
        </div>
    );
}
