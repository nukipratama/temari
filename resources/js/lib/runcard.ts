import type { ActivityDetail, Rarity, ZonePct } from '@/types/inertia';

import {
    formatDuration,
    formatDurationHMS,
    formatKm,
    formatNaiveIdDate,
    paceSecPerKm,
    formatPace,
} from '@/lib/pace';

// Mirrored word-for-word from App\Enums\Rarity::label(); types/generated.ts
// only emits RARITY_VALUES, not labels.
export const RARITY_LABELS: Record<Rarity, string> = {
    common: 'Common',
    uncommon: 'Uncommon',
    rare: 'Rare',
    epic: 'Epic',
    legendary: 'Legendary',
};

export const RARITY_ORDER: Rarity[] = [
    'common',
    'uncommon',
    'rare',
    'epic',
    'legendary',
];

// Escalating "set symbol" glyph per rarity (circle to star), TCG-style.
export const RARITY_SYMBOL: Record<Rarity, string> = {
    common: '●',
    uncommon: '◆',
    rare: '★',
    epic: '✦',
    legendary: '✺',
};

// Loot-ladder rarity hex — mirrors the --color-rarity-* tokens in app.css.
// Lives here for the share-card SVG, where a CSS var can't reach.
export const RARITY_HEX: Record<Rarity, string> = {
    common: '#7d8694',
    uncommon: '#2fb350',
    rare: '#2f81f7',
    epic: '#a855f7',
    legendary: '#f5a623',
};

// The only rarity colours allowed to carry text or an icon on paper.
export const RARITY_INK: Record<Rarity, string> = {
    common: 'text-rarity-common-ink',
    uncommon: 'text-rarity-uncommon-ink',
    rare: 'text-rarity-rare-ink',
    epic: 'text-rarity-epic-ink',
    legendary: 'text-rarity-legendary-ink',
};

// Parse a "M:SS" pace string to seconds. Null on malformed input.
function parsePaceSeconds(mmss: string): number | null {
    const match = /^(\d+):(\d{2})$/.exec(mmss.trim());
    return match ? Number(match[1]) * 60 + Number(match[2]) : null;
}

// Per-km pace seconds from stream_summary, a pace-shape fallback for when a run has no GPS polyline. Empty when no per-km data exists.
function paceShapeFromDetail(detail?: ActivityDetail | null): number[] {
    const perKm = detail?.stream_summary?.per_km;
    if (!perKm?.length) return [];
    return perKm
        .map((split) => parsePaceSeconds(split.pace))
        .filter((seconds): seconds is number => seconds !== null);
}

// Mean per-km cadence (spm) from stream_summary, rounded. Null when no cadence
// data exists on any split.
export function avgCadenceFromDetail(
    detail?: ActivityDetail | null,
): number | null {
    const perKm = detail?.stream_summary?.per_km;
    if (!perKm?.length) return null;
    const cadences = perKm
        .map((split) => split.avg_cadence_spm)
        .filter((spm): spm is number => spm != null && spm > 0);
    if (cadences.length === 0) return null;
    return Math.round(
        cadences.reduce((sum, spm) => sum + spm, 0) / cadences.length,
    );
}

// The fastest single km as its "M:SS" pace string. Null when no per-km data.
export function fastestKmFromDetail(
    detail?: ActivityDetail | null,
): string | null {
    const perKm = detail?.stream_summary?.per_km;
    if (!perKm?.length) return null;
    let best: { pace: string; seconds: number } | null = null;
    for (const split of perKm) {
        const seconds = parsePaceSeconds(split.pace);
        if (seconds !== null && (best === null || seconds < best.seconds)) {
            best = { pace: split.pace, seconds };
        }
    }
    return best?.pace ?? null;
}

// HR zone distribution (% per Z1..Z5) from stream_summary. Null when the run
// has no zone data (e.g. no HR), so callers can hide the zone bar.
export function zonePctFromDetail(
    detail?: ActivityDetail | null,
): ZonePct | null {
    const zones = detail?.stream_summary?.time_in_zone_pct;
    if (zones == null) return null;
    const hasData = (['Z1', 'Z2', 'Z3', 'Z4', 'Z5'] as const).some(
        (z) => (zones[z] ?? 0) > 0,
    );
    return hasData ? zones : null;
}

/** The display-formatted secondary stats a `Card` shows (assignable to CardStats). */
export interface CardStatStrings {
    pace?: string;
    hr?: string;
    cadence?: string;
    fastestKm?: string;
    elevation?: string;
}

/**
 * Derive a card's display stats (pace · HR · cadence · fastest km) from a run's
 * detail, in one place — every `<Card stats={...}>` call site feeds from this so
 * the `${x} bpm` / `${x} spm` / `${pace}/km` formatting can't drift. Each value is
 * omitted (not "—") when its source is missing, matching the card's honest-cells rule.
 */
function buildCardStats(detail?: ActivityDetail | null): CardStatStrings {
    const paceSec = paceSecPerKm(detail?.elapsed_time, detail?.distance);
    const cadence = avgCadenceFromDetail(detail);
    const fastestKm = fastestKmFromDetail(detail);
    return {
        pace: paceSec != null ? `${formatPace(paceSec)}/km` : undefined,
        hr:
            detail?.average_heartrate != null
                ? `${Math.round(detail.average_heartrate)} bpm`
                : undefined,
        cadence: cadence != null ? `${cadence} spm` : undefined,
        fastestKm: fastestKm != null ? `${fastestKm}/km` : undefined,
        elevation:
            detail?.total_elevation_gain != null
                ? `${Math.round(detail.total_elevation_gain)} m`
                : undefined,
    };
}

/** The shared `<Card>` prop bag derived from a run's detail. */
export interface CardPropsFromDetail {
    km: string;
    duration: string;
    trimp: string;
    subtitle: string | null;
    stats: CardStatStrings;
    zonePct: ZonePct | null;
    paceShape: number[];
}

export interface CardPropsOptions {
    /**
     * Duration display: `'hms'` (digital "30:10", default) or `'words'`
     * ("30 min 10 sec"). Cards use HMS so the fixed-width stat-grid cell
     * doesn't clip the long words form under `truncate`.
     */
    durationFormat?: 'words' | 'hms';
}

/**
 * Derive the `km/duration/trimp/subtitle/stats/zonePct/paceShape` prop bag a
 * `<Card>` renders from a run's detail, in one place. Every `<Card>` call site
 * feeds from this so the `… != null ? … : '—'` sentinels can't drift. `subtitle`
 * is `null` when detail is absent (callers that always have a detail get the
 * built string). `trimp` is a string (Card accepts `string | number`).
 */
export function cardPropsFromDetail(
    detail?: ActivityDetail | null,
    { durationFormat = 'hms' }: CardPropsOptions = {},
): CardPropsFromDetail {
    const duration =
        detail?.elapsed_time == null
            ? '—'
            : durationFormat === 'hms'
              ? formatDurationHMS(detail.elapsed_time)
              : formatDuration(detail.elapsed_time);
    return {
        km: formatKm(detail?.distance),
        duration,
        trimp:
            detail?.trimp_edwards == null
                ? '—'
                : String(Math.round(detail.trimp_edwards)),
        subtitle: detail
            ? `${detail.name ?? 'Run'} · ${formatNaiveIdDate(detail.start_date_local, 'short')}`
            : null,
        stats: buildCardStats(detail),
        zonePct: zonePctFromDetail(detail),
        paceShape: paceShapeFromDetail(detail),
    };
}
