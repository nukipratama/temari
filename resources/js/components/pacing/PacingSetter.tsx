import { router } from '@inertiajs/react';
import { useId, useState } from 'react';

import type { SplitsByPosition } from '@/types/inertia';

import { PacingHalves } from '@/components/pacing/PacingSplits';
import PacingSplitStrip from '@/components/pacing/PacingSplitStrip';
import FieldError from '@/components/ui/FieldError';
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
 * splits while dragging and saved once the drag ends.
 */
export default function PacingSetter({
    position,
    byPosition,
    url,
    only,
    className,
}: Readonly<PacingSetterProps>) {
    const inputId = useId();
    const [draft, setDraft] = useState<number | null>(null);
    const [saved, setSaved] = useState(position);
    const [error, setError] = useState<string | null>(null);
    if (saved !== position) {
        setSaved(position);
        setDraft(null);
    }
    const shown = draft ?? position;
    const splits = byPosition[String(shown)] ?? [];

    const commit = () => {
        if (draft === null || draft === position) {
            return;
        }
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
            },
        );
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
                    type="range"
                    aria-label="pacing"
                    min={-PACING_MAX_POSITION}
                    max={PACING_MAX_POSITION}
                    step={1}
                    value={shown}
                    aria-valuetext={pacingValueText(shown)}
                    onChange={(event) => setDraft(Number(event.target.value))}
                    onPointerUp={commit}
                    onKeyUp={commit}
                    className="effort-range absolute inset-0 w-full"
                />
            </div>
            <PacingHalves splits={splits} className="mt-2" />
            <PacingSplitStrip splits={splits} className="mt-3" />
            <FieldError message={error} />
        </div>
    );
}
