import { useId, useState } from 'react';

import type { WeeklySnapshotWithRecap } from '@/types/inertia';

import { cn } from '@/lib/cn';
import {
    formStatusLabel,
    formStatusMeaning,
    formStatusWord,
    loadBalanceOf,
} from '@/lib/formStatus';
import { METRIC_GLOSSARY } from '@/lib/metricGlossary';
import { DECOUPLING_HIGH_PCT } from '@/types/generated';

interface StatMetric {
    key: string;
    word: string;
    value: string;
    flagged: boolean;
    explanation: string;
}

function buildMetrics(snapshot: WeeklySnapshotWithRecap): StatMetric[] {
    const metrics: StatMetric[] = [];

    if (snapshot.avg_decoupling_v2 !== null) {
        const flagged = snapshot.avg_decoupling_v2 >= DECOUPLING_HIGH_PCT;
        const value = `${snapshot.avg_decoupling_v2.toFixed(1)}%`;
        metrics.push({
            key: 'decoupling',
            word: 'drift',
            value,
            flagged,
            explanation: flagged
                ? `drift ${value}: your heart rate crept up in the second half of your runs this week.`
                : METRIC_GLOSSARY.decoupling.body,
        });
    }

    if (snapshot.form_status !== null) {
        metrics.push({
            key: 'form',
            word: 'load balance',
            value: formStatusWord(snapshot.form_status),
            flagged: loadBalanceOf(snapshot.form_status) === 'heavy',
            explanation: formStatusMeaning(snapshot.form_status),
        });
    }

    return metrics;
}

/** Whether one of the week's numbers is past its alarm. */
export function hasFlaggedMetric(snapshot: WeeklySnapshotWithRecap): boolean {
    return buildMetrics(snapshot).some((metric) => metric.flagged);
}

/** The one line a closed recap shows: the week's load, and any number past its alarm. */
export function weekHeadline(
    snapshot: WeeklySnapshotWithRecap,
): string | undefined {
    const parts = buildMetrics(snapshot)
        .filter((metric) => metric.flagged || metric.key === 'form')
        .map((metric) => `${metric.word} ${metric.value}`);

    return parts.length > 0 ? parts.join(' · ') : undefined;
}

/** The week read by rule, shown until its narration is written. */
export function weekFallback(snap: WeeklySnapshotWithRecap): string {
    const parts: string[] = [];
    if (snap.runs !== null && snap.distance_km !== null) {
        parts.push(
            `you ran ${snap.runs}x this week for ${snap.distance_km.toFixed(1)} km.`,
        );
    }
    if (snap.form !== null && snap.form_status) {
        const formLabel = formStatusLabel(snap.form_status);
        parts.push(
            `load balance ${snap.form >= 0 ? '+' : ''}${snap.form.toFixed(1)}, ${formLabel.toLowerCase()}.`,
        );
    }
    if (parts.length === 0) {
        return 'no data for this week yet, hang tight.';
    }
    return parts
        .map((part) =>
            parts.length > 1
                ? part.charAt(0).toUpperCase() + part.slice(1)
                : part,
        )
        .join(' ');
}

/**
 * The week's numbers as one tappable line, shown above a week's narration
 * and shared by the feed's recap card and the calendar's week row.
 * Tapping a metric word reveals a plain explanation inline; a metric past its
 * alarm threshold opens by default with a deterministic, rule-based read.
 */
export default function WeeklyStatLine({
    snapshot,
}: Readonly<{ snapshot: WeeklySnapshotWithRecap }>) {
    const metrics = buildMetrics(snapshot);
    const [overrides, setOverrides] = useState<Record<string, boolean>>({});
    const baseId = useId();

    if (metrics.length === 0) {
        return null;
    }

    const isOpen = (metric: StatMetric) =>
        overrides[metric.key] ?? metric.flagged;

    const toggle = (metric: StatMetric) =>
        setOverrides((prev) => ({
            ...prev,
            [metric.key]: !isOpen(metric),
        }));

    return (
        <div>
            <p className="type-label text-text-2">
                {metrics.map((metric, index) => {
                    const open = isOpen(metric);
                    const explainerId = `${baseId}-${metric.key}`;

                    return (
                        <span key={metric.key}>
                            {index > 0 && ' · '}
                            <button
                                type="button"
                                onClick={() => toggle(metric)}
                                aria-expanded={open}
                                aria-controls={open ? explainerId : undefined}
                                className={cn(
                                    'pressable focus-ring rounded-xs underline decoration-dotted decoration-1 underline-offset-2',
                                    metric.flagged
                                        ? 'text-ember-ink'
                                        : 'text-foreground',
                                )}
                            >
                                {metric.word}
                            </button>{' '}
                            <span
                                className={cn(
                                    'tabular-nums',
                                    metric.flagged && 'text-ember-ink',
                                )}
                            >
                                {metric.value}
                            </span>
                        </span>
                    );
                })}
            </p>
            {metrics
                .filter((metric) => isOpen(metric))
                .map((metric) => (
                    <p
                        key={metric.key}
                        id={`${baseId}-${metric.key}`}
                        className="type-label mt-1 text-text-2"
                    >
                        {metric.explanation}
                    </p>
                ))}
        </div>
    );
}
