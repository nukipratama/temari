import { router } from '@inertiajs/react';
import { useEffect, useId, useRef, useState } from 'react';

import type { SplitsByPosition } from '@/types/inertia';

import { PacingHalves } from '@/components/pacing/PacingSplits';
import PacingSplitStrip from '@/components/pacing/PacingSplitStrip';
import FieldError from '@/components/ui/FieldError';
import PillButton from '@/components/ui/PillButton';
import { cn } from '@/lib/cn';
import { PACING_POSITIONS, pacingValueText, spreadLabel } from '@/lib/pacing';
import { PACING_MAX_POSITION } from '@/types/generated';

interface PacingSetterProps {
    position: number;
    byPosition: SplitsByPosition;
    /** Where the chosen position is saved with `PATCH {position}`. */
    url: string;
    /** The props the save reloads. */
    only: string[];
    className?: string;
}

/**
 * Setter A: a slider from start slower through even to start faster, its
 * spread and halves, and every km's target pace, previewed from the server's
 * splits while dragging, saved only when the athlete presses save.
 */
export default function PacingSetter({
    position,
    byPosition,
    url,
    only,
    className,
}: Readonly<PacingSetterProps>) {
    const inputId = useId();
    const sliderRef = useRef<HTMLInputElement>(null);
    const [draft, setDraft] = useState<number | null>(null);
    const [saved, setSaved] = useState(position);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const refocusAfterSaveRef = useRef(false);
    useEffect(() => {
        if (!saving && refocusAfterSaveRef.current) {
            refocusAfterSaveRef.current = false;
            sliderRef.current?.focus();
        }
    }, [saving]);
    if (saved !== position) {
        setSaved(position);
        setDraft(null);
    }
    const shown = draft ?? position;
    const changed = draft !== null && draft !== position;
    const splits = byPosition[String(shown)] ?? [];

    const returnToSlider = () => {
        setDraft(null);
        sliderRef.current?.focus();
    };

    const save = () => {
        setSaving(true);
        router.patch(
            url,
            { position: draft },
            {
                preserveScroll: true,
                only,
                onSuccess: () => {
                    setError(null);
                    setDraft(null);
                },
                onError: (errors) => {
                    setError(Object.values(errors)[0] ?? null);
                    setDraft(null);
                },
                onFinish: () => {
                    refocusAfterSaveRef.current = true;
                    setSaving(false);
                },
            },
        );
    };

    const cancel = () => {
        setError(null);
        returnToSlider();
    };

    return (
        <div className={className}>
            <div className="flex items-baseline justify-between gap-2">
                <span className="text-label-micro text-text-3" aria-hidden>
                    start slower
                </span>
                <output
                    htmlFor={inputId}
                    className="font-mono text-sm font-bold text-foreground tabular-nums"
                >
                    {spreadLabel(shown)}
                </output>
                <span className="text-label-micro text-text-3" aria-hidden>
                    start faster
                </span>
            </div>
            <div className="relative mt-1 h-6">
                <div
                    className="absolute inset-x-2.5 top-1/2 flex -translate-y-1/2 items-center justify-between"
                    aria-hidden
                >
                    <span className="absolute inset-x-0 h-0.5 rounded-full bg-border" />
                    {PACING_POSITIONS.map((tick) => (
                        <span
                            key={tick}
                            className={cn(
                                'relative w-0.5 rounded-full',
                                tick === 0
                                    ? 'h-3 bg-foreground'
                                    : 'h-1.5 bg-border-strong',
                            )}
                        />
                    ))}
                </div>
                <input
                    id={inputId}
                    ref={sliderRef}
                    type="range"
                    aria-label="pacing"
                    min={-PACING_MAX_POSITION}
                    max={PACING_MAX_POSITION}
                    step={1}
                    value={shown}
                    aria-valuetext={pacingValueText(shown)}
                    disabled={saving}
                    onChange={(event) => setDraft(Number(event.target.value))}
                    className="effort-range absolute inset-0 w-full"
                />
            </div>
            <PacingHalves splits={splits} className="mt-2" />
            <PacingSplitStrip splits={splits} className="mt-3" />
            {changed && (
                <div className="mt-3 flex justify-end gap-2">
                    <PillButton
                        type="button"
                        tone="outline"
                        size="sm"
                        disabled={saving}
                        onClick={cancel}
                    >
                        cancel
                    </PillButton>
                    <PillButton
                        type="button"
                        tone="horizon"
                        size="sm"
                        disabled={saving}
                        onClick={save}
                    >
                        {saving ? 'saving…' : 'save'}
                    </PillButton>
                </div>
            )}
            <FieldError message={error} />
        </div>
    );
}
