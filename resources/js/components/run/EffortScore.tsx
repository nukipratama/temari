import { router } from '@inertiajs/react';
import { useId, useState } from 'react';

import TemariMascot from '@/components/temari/TemariMascot';
import Chip from '@/components/ui/Chip';
import Eyebrow from '@/components/ui/Eyebrow';
import PillButton from '@/components/ui/PillButton';
import { useSharedProps } from '@/hooks/useSharedProps';
import { showToast } from '@/hooks/useToast';
import { cn } from '@/lib/cn';
import { EFFORT_ICON_CLASS } from '@/lib/effort';
import {
    EFFORT_MAX,
    EFFORT_MIN,
    effortBand,
    effortPose,
    effortWord,
} from '@/lib/perceivedEffort';

const UNRATED_START = 5;

const VOICE_LINE = "forget the watch. how'd that one feel?";

const SEGMENT_FILL = {
    easy: 'bg-leaf',
    steady: 'bg-citrus',
    hard: 'bg-ember',
} as const;

const CHIP_TINT = {
    easy: 'bg-leaf/15',
    steady: 'bg-citrus/15',
    hard: 'bg-ember/15',
} as const;

const ZONES = [
    { label: 'easy', span: 'col-span-4' },
    { label: 'steady', span: 'col-span-2' },
    { label: 'hard', span: 'col-span-4' },
] as const;

const SCORES = Array.from(
    { length: EFFORT_MAX - EFFORT_MIN + 1 },
    (_, i) => EFFORT_MIN + i,
);

const quietButton =
    'pressable focus-ring rounded-xs text-[0.71875rem] font-bold text-text-2 hover:text-foreground disabled:opacity-60';

function effortUrl(activityId: number): string {
    return `/activities/${activityId}/effort`;
}

function ScoreError() {
    const error = useSharedProps().errors?.score;

    return error ? (
        <p className="mt-2 text-xs text-ember-ink" role="alert">
            {error}
        </p>
    ) : null;
}

export function EffortChip({
    score,
    className,
}: Readonly<{ score: number; className?: string }>) {
    const band = effortBand(score);

    return (
        <Chip
            className={cn(CHIP_TINT[band], EFFORT_ICON_CLASS[band], className)}
        >
            <span className="font-bold tabular-nums">{score}/10</span>
            {` · ${effortWord(score)}`}
        </Chip>
    );
}

/** The saved score on one row; tapping it reopens the picker. */
export function EffortSaved({
    score,
    onChange,
}: Readonly<{ score: number; onChange: () => void }>) {
    return (
        <button
            type="button"
            className="pad-card pressable focus-ring flex w-full items-center justify-between gap-3 rounded-panel bg-card text-left transition-colors hover:bg-muted"
            aria-label={`change effort score, ${score} of 10, ${effortWord(score)}`}
            onClick={onChange}
        >
            <span className="type-body font-bold">how it felt</span>
            <EffortChip score={score} />
        </button>
    );
}

/** How hard a run felt, on Foster's CR-10 scale. */
export function EffortPicker({
    activityId,
    saved,
    onClose,
}: Readonly<{
    activityId: number;
    saved: number | null;
    onClose: () => void;
}>) {
    const inputId = useId();
    const [draft, setDraft] = useState<number | null>(saved);
    const [processing, setProcessing] = useState(false);

    return (
        <div className="rounded-panel bg-stat-ground px-4 pb-3 pt-3.5 text-foreground">
            <div className="grid grid-cols-[44px_minmax(0,1fr)] items-center gap-x-2.5">
                <TemariMascot pose={effortPose(draft)} size={44} />
                <div className="min-w-0">
                    <Eyebrow token="small" tone="ink-2">
                        Gut check
                    </Eyebrow>
                    <label
                        htmlFor={inputId}
                        className="mt-0.5 block font-serif text-quote-md italic text-foreground"
                    >
                        {VOICE_LINE}
                    </label>
                </div>
            </div>

            <div
                data-score-row
                className="mt-2.5 flex items-center justify-between gap-3"
            >
                <p className="flex flex-wrap items-baseline gap-x-1.5">
                    <span
                        className={cn(
                            'text-stat',
                            draft === null && 'text-text-3',
                        )}
                    >
                        {draft ?? '–'}
                    </span>
                    <span className="text-label-small text-text-3">/ 10</span>
                    <span
                        className={cn(
                            'ml-1 text-sm font-semibold',
                            draft === null
                                ? 'text-text-3'
                                : EFFORT_ICON_CLASS[effortBand(draft)],
                        )}
                    >
                        {draft === null ? 'drag to rate' : effortWord(draft)}
                    </span>
                </p>
                <div className="flex flex-none items-center gap-4">
                    {saved !== null && (
                        <>
                            <button
                                type="button"
                                className={quietButton}
                                disabled={processing}
                                onClick={() =>
                                    router.delete(effortUrl(activityId), {
                                        preserveScroll: true,
                                        onStart: () => setProcessing(true),
                                        onFinish: () => setProcessing(false),
                                        onSuccess: () => {
                                            onClose();
                                            showToast('effort cleared');
                                        },
                                    })
                                }
                            >
                                clear
                            </button>
                            <button
                                type="button"
                                className={quietButton}
                                disabled={processing}
                                onClick={onClose}
                            >
                                cancel
                            </button>
                        </>
                    )}
                    <PillButton
                        tone="horizon"
                        size="sm"
                        disabled={draft === null || processing}
                        onClick={() =>
                            router.patch(
                                effortUrl(activityId),
                                { score: draft },
                                {
                                    preserveScroll: true,
                                    onStart: () => setProcessing(true),
                                    onFinish: () => setProcessing(false),
                                    onSuccess: onClose,
                                },
                            )
                        }
                    >
                        save
                    </PillButton>
                </div>
            </div>

            <div className="relative mt-1.5 h-6">
                <div
                    className="absolute inset-x-0 top-1/2 flex h-2 -translate-y-1/2 gap-0.5"
                    aria-hidden
                >
                    {SCORES.map((score) => (
                        <span
                            key={score}
                            className={cn(
                                'flex-1 first:rounded-l-sm last:rounded-r-sm',
                                SEGMENT_FILL[effortBand(score)],
                            )}
                        />
                    ))}
                </div>
                <input
                    id={inputId}
                    type="range"
                    min={EFFORT_MIN}
                    max={EFFORT_MAX}
                    step={1}
                    value={draft ?? UNRATED_START}
                    data-rated={draft !== null}
                    aria-valuetext={
                        draft === null
                            ? 'not rated yet'
                            : `${draft} of 10, ${effortWord(draft)}`
                    }
                    onChange={(event) => setDraft(Number(event.target.value))}
                    className="effort-range absolute inset-y-0 left-[calc(5%-0.625rem)] w-[calc(90%+1.25rem)]"
                />
            </div>
            <div
                className="mt-1 grid grid-cols-10 gap-0.5 text-center"
                aria-hidden
            >
                {ZONES.map((zone) => (
                    <span
                        key={zone.label}
                        className={cn(
                            'text-label-micro text-text-3',
                            zone.span,
                        )}
                    >
                        {zone.label}
                    </span>
                ))}
            </div>
            <ScoreError />
        </div>
    );
}
