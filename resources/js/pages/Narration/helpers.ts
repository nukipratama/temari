import { router } from '@inertiajs/react';

import { formatMonthDayId, formatWeekdayDayId } from '@/lib/pace';

import type { RangeToken, RuleBasedReasons } from './types';

const numberFmt = new Intl.NumberFormat('en-US');

export const OVERVIEW_PATH = '/devtools/narration';

export function athletePath(userId: number): string {
    return `${OVERVIEW_PATH}/athletes/${userId}`;
}

export function fmt(n: number): string {
    return numberFmt.format(n);
}

/**
 * Format a cost as a currency string, scaled to the budget's currency. A
 * non-zero sub-cent amount keeps four decimals so it never reads as free.
 */
export function formatCost(amount: number, currency: string): string {
    const subCent = amount !== 0 && Math.abs(amount) < 0.01;

    return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency,
        currencyDisplay: 'narrowSymbol',
        minimumFractionDigits: subCent ? 4 : 2,
        maximumFractionDigits: subCent ? 4 : 2,
    }).format(amount);
}

export function formatTimestamp(iso: string | null): string {
    if (iso === null) {
        return '—';
    }

    return new Date(iso).toLocaleString('en-US', {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

interface ReportFilters {
    range: RangeToken;
    from: string;
    to: string;
    kind: string | null;
    origin: string | null;
    athlete?: number | null;
}

/**
 * Navigate the report. A preset range travels as a self-correcting `range`
 * token (resolved server-side, never stale); a custom From/To window
 * travels as absolute `from`/`to`.
 */
export function navigate({
    range,
    from,
    to,
    kind,
    origin,
    athlete = null,
}: ReportFilters): void {
    const params: Record<string, string> = {};
    if (range === 'custom') {
        params.from = from;
        params.to = to;
    } else {
        params.range = range;
    }
    if (kind !== null) {
        params.kind = kind;
    }
    if (origin !== null) {
        params.origin = origin;
    }
    if (athlete !== null) {
        params.athlete = String(athlete);
    }
    router.get(OVERVIEW_PATH, params, {
        preserveState: true,
        preserveScroll: true,
    });
}

/** Build a durable, date-free preset href that preserves the active filters. */
export function presetHref(
    token: RangeToken,
    kind: string | null,
    origin: string | null = null,
    athlete: number | null = null,
): string {
    const params = new URLSearchParams({ range: token });
    if (kind !== null) {
        params.set('kind', kind);
    }
    if (origin !== null) {
        params.set('origin', origin);
    }
    if (athlete !== null) {
        params.set('athlete', String(athlete));
    }
    return `${OVERVIEW_PATH}?${params.toString()}`;
}

export const PRESETS: ReadonlyArray<{ token: RangeToken; label: string }> = [
    { token: 'today', label: 'today' },
    { token: '7d', label: '7 days' },
    { token: '30d', label: '30 days' },
    { token: 'month', label: 'this month' },
    { token: 'all', label: 'all' },
];

export function formatDayLabel(day: string): string {
    return formatMonthDayId(new Date(day + 'T00:00:00'));
}

export function formatDayLabelShort(day: string): string {
    return formatWeekdayDayId(new Date(day + 'T00:00:00'));
}

/** The athlete's display name, falling back to the bare id for a deleted one. */
export function athleteLabel(name: string | null, userId: number): string {
    return name ?? `User #${userId}`;
}

/** Why auto-dispatch is stopped right now, for the fault region. */
export const PAUSE_LABEL: Record<string, string> = {
    suppressed: 'dispatch suppressed',
    kill_switch: 'kill switch off',
    auto_dispatch: 'auto-dispatch off',
    unconfigured: 'gateway not configured',
    config: 'gateway config breaker tripped',
    cost_ceiling: 'tokengate budget spent',
};

/** Why a rule-based fill happened, for the served-rule-based ledger. */
export const REASON_LABEL: Record<keyof RuleBasedReasons, string> = {
    demo: 'demo account',
    capped: 'daily ceiling reached',
    return: 'return backfill',
    history: 'history backfill',
    short_run: 'run too short to narrate',
    content_filter: 'content filter tripped',
    rejected_output: 'rejected twice by its check',
    unattributed: 'no reason recorded',
};

/** Reasons whose presence signals something worth a look, not routine cover. */
export const FLAGGED_REASONS: ReadonlySet<keyof RuleBasedReasons> = new Set([
    'content_filter',
    'rejected_output',
    'unattributed',
]);

/** `${n} ${word}` with a trailing `s` unless n is exactly one. */
export function plural(n: number, word: string): string {
    return `${n} ${word}${n === 1 ? '' : 's'}`;
}

export function median(values: readonly number[]): number {
    if (values.length === 0) {
        return 0;
    }
    const sorted = [...values].sort((a, b) => a - b);
    const mid = Math.floor(sorted.length / 2);
    const upper = sorted[mid] ?? 0;
    return sorted.length % 2 === 1
        ? upper
        : ((sorted[mid - 1] ?? 0) + upper) / 2;
}
