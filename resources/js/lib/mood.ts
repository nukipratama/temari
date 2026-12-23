import type { Mood } from '@/types/inertia';

import { PALETTE } from '@/lib/chartTokens';

export const MOOD_LABEL: Record<Mood, string> = {
    blazing: 'blazing',
    easy: 'smooth',
    gassed: 'gassed',
    wobbly: 'wobbly',
    overloaded: 'overloaded',
    chill: 'chill',
};

// Solid mood fill (bg-mood-{key}); used by the dots in MoodChip and RunListRow.
export const MOOD_FILL: Record<Mood, string> = {
    blazing: 'bg-mood-blazing',
    easy: 'bg-mood-easy',
    gassed: 'bg-mood-gassed',
    wobbly: 'bg-mood-wobbly',
    overloaded: 'bg-mood-overloaded',
    chill: 'bg-mood-chill',
};

// Soft tinted fill (bg-mood-{key}-bg); use for chip backgrounds where text sits on top.
export const MOOD_SOFT_FILL: Record<Mood, string> = {
    blazing: 'bg-mood-blazing-bg',
    easy: 'bg-mood-easy-bg',
    gassed: 'bg-mood-gassed-bg',
    wobbly: 'bg-mood-wobbly-bg',
    overloaded: 'bg-mood-overloaded-bg',
    chill: 'bg-mood-chill-bg',
};

// Label colour (text-mood-{key}-ink). The soft fill above is fixed identity and
// stays pale on both grounds, so text on it must be pinned rather than inherited.
export const MOOD_INK: Record<Mood, string> = {
    blazing: 'text-mood-blazing-ink',
    easy: 'text-mood-easy-ink',
    gassed: 'text-mood-gassed-ink',
    wobbly: 'text-mood-wobbly-ink',
    overloaded: 'text-mood-overloaded-ink',
    chill: 'text-mood-chill-ink',
};

// Canonical mood ordering for legends + filter rows (best-day → rest-day).
export const MOOD_ORDER: ReadonlyArray<Mood> = [
    'blazing',
    'easy',
    'wobbly',
    'gassed',
    'overloaded',
    'chill',
];

export function moodSigilColor(mood: Mood): string {
    switch (mood) {
        case 'blazing':
            return PALETTE.citrus;
        case 'easy':
            return PALETTE.leaf;
        case 'gassed':
            return PALETTE.gassed;
        case 'wobbly':
            return PALETTE.ember;
        case 'overloaded':
            return PALETTE.overloaded;
        case 'chill':
        default:
            return PALETTE.chill;
    }
}
