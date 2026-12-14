import type { SplitKind, SplitSegment, SplitsPayload } from '@/lib/card/types';

import { formatPace } from '@/lib/pace';

/**
 * The splits layout's reading of a run: one bar per segment, scaled honestly
 * on speed, and the rows a print sets numbers for. A run of more than ten full
 * km prints whole-km chunks, and a session of more than ten reps wraps its rows
 * into two columns.
 */

export const MAX_PRINTED = 10;

/** Speed at this share of the fastest bar draws at the floor, the fastest at full height. */
export const SCALE_FLOOR = 0.6;

export const MIN_STRENGTH = 0.12;

export const RECOVERY_STRENGTH = 0.07;

export interface Bar {
    kind: SplitKind;
    metres: number;
    seconds: number;
    /** 0..1, faster is stronger. */
    strength: number;
    fastest: boolean;
}

export interface PrintedRow {
    kind: SplitKind | 'chunk';
    label: string;
    metres: number;
    seconds: number;
    /** The first and last segment index the row covers. */
    from: number;
    to: number;
    fastest: boolean;
    by: 'time' | 'distance';
}

export function paceOf(metres: number, seconds: number): number {
    return seconds / (metres / 1000);
}

/** Within this share of a round 100 m, a length prints as the round figure. */
export const ROUND_LENGTH_SHARE = 0.05;

export function formatLength(metres: number): string {
    if (metres >= 1000) return `${(metres / 1000).toFixed(1)} km`;
    const round = Math.round(metres / 100) * 100;
    const shown =
        round > 0 && Math.abs(metres - round) <= round * ROUND_LENGTH_SHARE
            ? round
            : Math.round(metres);

    return `${shown} m`;
}

/** Within this many seconds of a whole or half minute, a rep's time prints as that figure. */
export const ROUND_TIME_TOLERANCE_SEC = 3;

export function formatDuration(seconds: number): string {
    const nearest = Math.round(seconds / 30) * 30;
    const snapped =
        nearest > 0 && Math.abs(seconds - nearest) <= ROUND_TIME_TOLERANCE_SEC
            ? nearest
            : Math.round(seconds);
    if (snapped < 120) return `${snapped} s`;
    if (snapped % 60 === 0) return `${snapped / 60} min`;

    return `${Math.floor(snapped / 60)}:${String(snapped % 60).padStart(2, '0')}`;
}

export function isQuiet(kind: SplitKind | 'chunk'): boolean {
    return kind === 'warmup' || kind === 'cooldown';
}

function speedOf(each: { metres: number; seconds: number }): number {
    return each.seconds > 0 ? each.metres / each.seconds : 0;
}

/** Speed between {@link SCALE_FLOOR} and 1 of the fastest, mapped onto the bar's height. */
export function strengthOf(speed: number, top: number): number {
    if (top <= 0) return MIN_STRENGTH;
    const floor = top * SCALE_FLOOR;
    const share = Math.min(1, Math.max(0, (speed - floor) / (top - floor)));

    return MIN_STRENGTH + share * (1 - MIN_STRENGTH);
}

/** The kind that competes for fastest: the km in splits mode, the work rep in reps mode. */
function racingKind(splits: SplitsPayload): SplitKind {
    return splits.mode === 'reps' ? 'rep' : 'km';
}

function fastestOf<T extends { metres: number; seconds: number }>(
    list: T[],
    competes: (each: T) => boolean,
): number {
    let index = -1;
    let best = 0;
    list.forEach((each, i) => {
        const speed = speedOf(each);
        if (competes(each) && speed > best) {
            best = speed;
            index = i;
        }
    });

    return index;
}

/** The fastest speed the bars scale on: every stretch but a recovery or the partial km. */
function topSpeed(segments: SplitSegment[]): number {
    return Math.max(
        0,
        ...segments
            .filter((s) => s.kind !== 'recovery' && s.kind !== 'partial')
            .map(speedOf),
    );
}

/** The whole run's average speed on the bars' own scale. */
export function averageStrength(splits: SplitsPayload): number {
    const segments = splits.segments;

    return strengthOf(
        speedOf({
            metres: sum(segments, 'metres'),
            seconds: sum(segments, 'seconds'),
        }),
        topSpeed(segments),
    );
}

export function bars(splits: SplitsPayload): Bar[] {
    const segments = splits.segments;
    const top = topSpeed(segments);
    const racing = racingKind(splits);
    const fastest = fastestOf(segments, (s) => s.kind === racing);

    return segments.map((s, i) => ({
        kind: s.kind,
        metres: s.metres,
        seconds: s.seconds,
        strength:
            s.kind === 'recovery'
                ? RECOVERY_STRENGTH
                : strengthOf(speedOf(s), top),
        fastest: i === fastest,
    }));
}

export function repCount(splits: SplitsPayload): number {
    return splits.segments.filter((s) => s.kind === 'rep').length;
}

/** Whether the printed rows wrap into two columns. */
export function isWrapped(splits: SplitsPayload): boolean {
    return splits.mode === 'reps' && repCount(splits) > MAX_PRINTED;
}

export const MAX_TWO_COLUMNS = 20;

/** The columns a sticker sets its rows in: one, two above ten reps, three above twenty. */
export function stickerColumns(splits: SplitsPayload): 1 | 2 | 3 {
    if (splits.mode !== 'reps') return 1;

    return repCount(splits) > MAX_TWO_COLUMNS
        ? 3
        : repCount(splits) > MAX_PRINTED
          ? 2
          : 1;
}

/** Whole km per printed chunk: one until a run passes ten full km, then enough to print at most ten. */
export function chunkKm(fullKm: number): number {
    return fullKm > MAX_PRINTED ? Math.ceil(fullKm / MAX_PRINTED) : 1;
}

function withFastest(
    rows: PrintedRow[],
    racing: PrintedRow['kind'][],
): PrintedRow[] {
    const fastest = fastestOf(rows, (row) => racing.includes(row.kind));

    return rows.map((row, i) => ({ ...row, fastest: i === fastest }));
}

function sum(list: SplitSegment[], key: 'metres' | 'seconds'): number {
    return list.reduce((total, each) => total + each[key], 0);
}

function repRows(
    segments: SplitSegment[],
    by: 'time' | 'distance',
): PrintedRow[] {
    const rows: PrintedRow[] = [];
    let rep = 0;
    segments.forEach((s, i) => {
        if (s.kind === 'recovery') return;
        if (s.kind === 'rep') rep += 1;
        rows.push({
            kind: s.kind,
            label:
                s.kind === 'warmup'
                    ? 'WU'
                    : s.kind === 'cooldown'
                      ? 'CD'
                      : String(rep),
            metres: s.metres,
            seconds: s.seconds,
            from: i,
            to: i,
            fastest: false,
            by,
        });
    });

    return withFastest(rows, ['rep']);
}

function kmRows(segments: SplitSegment[]): PrintedRow[] {
    const full = segments
        .map((s, i) => ({ s, i }))
        .filter(({ s }) => s.kind === 'km');
    const size = chunkKm(full.length);
    const rows: PrintedRow[] = [];
    for (let start = 0; start < full.length; start += size) {
        const group = full.slice(start, start + size);
        const first = group[0];
        const last = group.at(-1);
        if (first === undefined || last === undefined) continue;
        const covered = group.map(({ s }) => s);
        rows.push({
            kind: size === 1 ? 'km' : 'chunk',
            label: String(start + group.length),
            metres: sum(covered, 'metres'),
            seconds: sum(covered, 'seconds'),
            from: first.i,
            to: last.i,
            fastest: false,
            by: 'distance',
        });
    }
    const ranked = withFastest(rows, ['km', 'chunk']);

    segments.forEach((s, i) => {
        if (s.kind !== 'partial') return;
        ranked.push({
            kind: 'partial',
            label: (sum(segments, 'metres') / 1000).toFixed(1),
            metres: s.metres,
            seconds: s.seconds,
            from: i,
            to: i,
            fastest: false,
            by: 'distance',
        });
    });

    return ranked;
}

/** The rows a print sets numbers for: every rep with its warm-up and cool-down, or the km or chunks plus the partial km. */
export function printedRows(splits: SplitsPayload): PrintedRow[] {
    return splits.mode === 'reps'
        ? repRows(splits.segments, splits.by ?? 'distance')
        : kmRows(splits.segments);
}

export function rowPace(row: { metres: number; seconds: number }): string {
    return formatPace(paceOf(row.metres, row.seconds));
}

/** A rep row's length and pace, e.g. "800 m · 4:05/km"; a km row's pace alone. */
export function rowText(row: PrintedRow): string {
    if (row.kind === 'km' || row.kind === 'chunk' || row.kind === 'partial') {
        return rowPace(row);
    }

    return `${rowSize(row)} · ${rowPace(row)}/km`;
}

/** A row's length, or a timed rep's duration. */
export function rowSize(row: PrintedRow): string {
    return row.kind === 'rep' && row.by === 'time'
        ? formatDuration(row.seconds)
        : formatLength(row.metres);
}

/** The session's name, e.g. "6 × 800 m" or "4 × 4 min", when every rep is the same length or time. */
export function sessionName(splits: SplitsPayload): string | null {
    if (splits.mode !== 'reps') return null;
    const timed = splits.by === 'time';
    const lengths = new Set(
        splits.segments
            .filter((s) => s.kind === 'rep')
            .map((s) =>
                timed ? formatDuration(s.seconds) : formatLength(s.metres),
            ),
    );
    const [only] = lengths;
    if (only === undefined || lengths.size > 1) return null;

    return `${repCount(splits)} × ${only}`;
}
