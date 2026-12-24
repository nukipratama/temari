import type { PrCategory } from '@/types/generated';

import { formatDurationHMS, formatPace } from '@/lib/pace';

export type RecordKind = 'distance' | 'pace';

interface RecordCategory {
    label: string;
    kind: RecordKind;
    /** What a run has to do to set this record, for a row that has none yet. */
    sets: string;
}

export const RECORD_CATEGORIES = {
    '1km': { label: '1 km', kind: 'distance', sets: 'run 1 km' },
    '5km': { label: '5 km', kind: 'distance', sets: 'run 5 km' },
    '10km': { label: '10 km', kind: 'distance', sets: 'run 10 km' },
    '15km': { label: '15 km', kind: 'distance', sets: 'run 15 km' },
    half_marathon: { label: 'half', kind: 'distance', sets: 'run 21.1 km' },
    marathon: { label: 'marathon', kind: 'distance', sets: 'run 42.2 km' },
    best_5min: { label: '5 min', kind: 'pace', sets: 'run 5 min' },
    best_10min: { label: '10 min', kind: 'pace', sets: 'run 10 min' },
    best_20min: { label: '20 min', kind: 'pace', sets: 'run 20 min' },
    best_30min: { label: '30 min', kind: 'pace', sets: 'run 30 min' },
    best_60min: { label: '60 min', kind: 'pace', sets: 'run 60 min' },
} as const satisfies Record<PrCategory, RecordCategory>;

export type RecordCategoryKey = keyof typeof RECORD_CATEGORIES;

/** One of the four race distances with its best, as Trends and Profile receive it. */
export interface RaceDistanceRecord {
    category: RecordCategoryKey;
    value_sec: number | null;
    set_at: string | null;
}

/** A record's value: a finish time for a distance, a pace for a held window. */
export function formatRecord(valueSec: number, kind: RecordKind): string {
    return kind === 'pace' ? formatPace(valueSec) : formatDurationHMS(valueSec);
}

/** One record in a list: its name, when it was set, then the time. */
export const RECORD_ROW_CLASS = 'flex min-h-11 items-center gap-3 py-1.5';
