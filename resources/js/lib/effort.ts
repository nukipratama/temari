import type { Effort } from '@/types/inertia';

/**
 * The 3px leading-edge stripe MASTER.md gives every run row, keyed by effort
 * (design-system/temari/MASTER.md § Effort colors). Square corners, border
 * only — never a fill. The colour sits on the left border alone, so a row
 * divider keeps its own colour; a dashed divider still needs a wrapper element.
 * `rest` and `unknown` are both achromatic; the border style (dashed vs solid)
 * tells them apart.
 */
export const EFFORT_STRIPE_CLASS: Record<Effort, string> = {
    easy: 'border-l-[3px] border-l-leaf',
    steady: 'border-l-[3px] border-l-citrus',
    hard: 'border-l-[3px] border-l-ember',
    rest: 'border-l-[3px] border-dashed border-l-border',
    unknown: 'border-l-[3px] border-l-border',
};

/**
 * The same effort colors as {@link EFFORT_STRIPE_CLASS}, moved to the bottom
 * edge for the calendar day cell, which already spends its leading edge on
 * the today/current-month treatment.
 */
export const EFFORT_EDGE_CLASS: Record<Effort, string> = {
    easy: 'border-b-[3px] border-solid border-leaf',
    steady: 'border-b-[3px] border-solid border-citrus',
    hard: 'border-b-[3px] border-solid border-ember',
    rest: 'border-b-[3px] border-dashed border-border',
    unknown: 'border-b-[3px] border-solid border-border',
};

/**
 * The same effort colors as {@link EFFORT_EDGE_CLASS}, as a label/icon color
 * (`-ink` tier — design-tokens.md's fill/text split, never the fill itself).
 * Rest and unknown stay the neutral foreground, matching their achromatic edge.
 */
export const EFFORT_ICON_CLASS: Record<Effort, string> = {
    easy: 'text-leaf-ink',
    steady: 'text-citrus-ink',
    hard: 'text-ember-ink',
    rest: 'text-foreground',
    unknown: 'text-foreground',
};

/**
 * A plan day's effort, read off its `session_type` (design-system/temari/MASTER.md
 * § Effort colors: easy → leaf, long/tempo → citrus, interval/race → ember,
 * rest stays achromatic). The one place session type maps to an effort.
 */
export function sessionTypeEffort(sessionType: string): Effort {
    switch (sessionType) {
        case 'easy':
            return 'easy';
        case 'long':
        case 'tempo':
            return 'steady';
        case 'interval':
        case 'race':
            return 'hard';
        case 'rest':
            return 'rest';
        default:
            return 'unknown';
    }
}

/** What a hero can be painted in: an effort, or race day, the one day in lime. */
export type HeroTone = Effort | 'race';

/** A tone as a solid block that carries text, with a label color that clears AA on it. */
export const EFFORT_BLOCK_CLASS: Record<HeroTone, string> = {
    easy: 'bg-leaf-deep text-cream',
    steady: 'bg-citrus text-sky',
    hard: 'bg-ember-deep text-cream',
    rest: 'bg-sky-2 text-cream',
    unknown: 'bg-sky-2 text-cream',
    race: 'bg-horizon text-sky',
};

/** An effort as a bar with no text on it. */
export const EFFORT_BAR_CLASS: Record<Effort, string> = {
    easy: 'bg-leaf',
    steady: 'bg-citrus',
    hard: 'bg-ember',
    rest: 'bg-text-3',
    unknown: 'bg-text-3',
};
