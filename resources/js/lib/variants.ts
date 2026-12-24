import { cva } from 'class-variance-authority';

/**
 * class-variance-authority variant matrices for the shared UI primitives; pair
 * with the {@link ./cn} merge helper so caller `className` overrides win.
 *
 * Plain data maps that are NOT style-variant matrices (mood → face/label/fill in
 * {@link ./mood}, icon-tile tones in {@link ./tones}) stay as `Record` lookups.
 */

/** The tone and size axes {@link pillButtonVariants} is built from. */
export const pillButtonVariantMap = {
    tone: {
        horizon: 'bg-horizon text-sky hover:bg-horizon-deep',
        sky: 'bg-foreground text-background hover:bg-foreground/85',
        ghost: 'bg-transparent text-foreground border-[1.5px] border-foreground/20 hover:border-foreground/40',
        outline:
            'bg-card border-[1.5px] border-border text-text-2 hover:border-foreground/40 hover:text-foreground',
        danger: 'bg-ember-deep text-cream hover:opacity-90',
        muted: 'bg-muted text-foreground hover:bg-accent',
    },
    size: {
        xs: 'h-8 gap-1.5 px-3 text-label-micro',
        sm: 'px-3.5 py-2 font-sans font-medium text-xs',
        md: 'px-[22px] py-3 font-sans font-medium text-sm',
    },
};

/** Pill button tone + size. Mirrors TONE_CLASS + size ternary in components/ui/PillButton.tsx. */
export const pillButtonVariants = cva(
    'pressable inline-flex items-center gap-2 rounded-full transition focus-ring disabled:pointer-events-none disabled:opacity-60',
    {
        variants: pillButtonVariantMap,
        defaultVariants: {
            tone: 'sky',
            size: 'md',
        },
    },
);

/** The tone and size axes {@link chipVariants} is built from. */
export const chipVariantMap = {
    tone: {
        neutral: 'bg-muted text-text-2',
        horizon: 'bg-horizon/[0.18] text-horizon-ink',
        positive: 'bg-leaf/[0.18] text-leaf-ink',
        warning: 'bg-ember/[0.18] text-ember-ink',
    },
    size: {
        sm: 'text-[0.6875rem]',
        md: 'text-xs',
    },
};

/** Chip tone + size. Mirrors TONE_CLASS + size ternary in components/ui/Chip.tsx. */
export const chipVariants = cva(
    'pad-chip inline-flex items-center gap-1 whitespace-nowrap rounded-full font-semibold tracking-[0.08em]',
    {
        variants: chipVariantMap,
        defaultVariants: {
            tone: 'neutral',
            size: 'sm',
        },
    },
);

/**
 * Icon button — square/round hit target for a bare icon (close ×, nav
 * arrows, modal dismiss).
 */
export const iconButtonVariants = cva(
    'pressable inline-flex min-h-11 min-w-11 items-center justify-center rounded-full transition text-text-2 hover:bg-muted hover:text-foreground focus-ring',
    {
        variants: {
            size: {
                sm: 'h-10 w-10',
                md: 'h-10 w-10',
            },
        },
        defaultVariants: {
            size: 'sm',
        },
    },
);

/** A bare icon in the top bar, in the ink `.top-bar` gives it. */
export const TOP_BAR_ICON_CLASS =
    'pressable focus-ring-top-bar relative inline-flex size-11 items-center justify-center rounded-full hover:opacity-70';

/**
 * Bordered action pill — the hairline outline for an inline action that is
 * not a choice (AskAboutRun's suggested questions). A "pick one" control is
 * the {@link ../components/ui/toggle-group} ToggleGroup instead.
 */
export const outlineChipVariants = cva(
    'focus-ring pressable inline-flex min-h-8 items-center gap-1.5 rounded-full border border-border px-3 py-1.5 text-label-micro text-text-3 transition hover:border-horizon/60 hover:text-foreground',
);

/**
 * Text/number/date field. `rounded-sm` is the radius scale's input corner. `sm`
 * is the inline field that sits in a row of controls, and shares `min-h-8` with
 * {@link outlineChipVariants} and the ToggleGroup's `sm` item so they line up: a
 * coarse pointer forces every field to 16px (see the iOS zoom note in app.css).
 */
export const inputVariants = cva(
    'focus-ring w-full border border-border bg-background rounded-sm text-foreground',
    {
        variants: {
            size: {
                sm: 'min-h-8 px-2.5 py-1 text-sm',
                md: 'px-3 py-2 text-sm',
            },
        },
        defaultVariants: { size: 'md' },
    },
);

/** Eyebrow's type tier: `title` is a sentence-case sans section label (`.text-eyebrow-*`), `caption` a caps data caption (`.text-label-*`). */
export const eyebrowVariantMap = {
    kind: {
        title: '',
        caption: '',
    },
    token: {
        micro: '',
        small: '',
        hero: '',
    },
    tone: {
        'ink-2': 'text-text-2',
        'ink-3': 'text-text-3',
        horizon: 'text-horizon',
        'horizon-ink': 'text-horizon-ink',
        'icon-accent': 'text-icon-accent',
    },
};

export const eyebrowVariants = cva('', {
    variants: eyebrowVariantMap,
    compoundVariants: [
        { kind: 'title', token: 'micro', class: 'text-eyebrow-micro' },
        { kind: 'title', token: 'small', class: 'text-eyebrow-small' },
        { kind: 'title', token: 'hero', class: 'text-eyebrow-hero' },
        { kind: 'caption', token: 'micro', class: 'text-label-micro' },
        { kind: 'caption', token: 'small', class: 'text-label-small' },
        { kind: 'caption', token: 'hero', class: 'text-label-hero' },
    ],
    defaultVariants: { kind: 'title' },
});

/**
 * Rarity → border + flag + corner scale, the one source of truth for the card
 * surfaces. `border` backs card/Card.tsx and card/RunCardMini.tsx; `flag` and
 * `corner` are the remaining two slots a card surface can opt into.
 */
export const rarityVariants = {
    border: cva('', {
        variants: {
            rarity: {
                common: 'border-rarity-common',
                uncommon: 'border-rarity-uncommon',
                rare: 'border-rarity-rare',
                epic: 'border-rarity-epic',
                legendary: 'border-rarity-legendary',
            },
        },
        defaultVariants: { rarity: 'epic' },
    }),
    flag: cva('', {
        variants: {
            rarity: {
                common: 'bg-rarity-common text-ink-on-rarity',
                uncommon: 'bg-rarity-uncommon text-ink-on-rarity',
                rare: 'bg-rarity-rare text-ink-on-rarity',
                epic: 'bg-rarity-epic text-ink-on-rarity',
                legendary: 'bg-rarity-legendary text-ink-on-rarity',
            },
        },
        defaultVariants: { rarity: 'epic' },
    }),
    corner: cva('', {
        variants: {
            rarity: {
                common: 'border-t-rarity-common',
                uncommon: 'border-t-rarity-uncommon',
                rare: 'border-t-rarity-rare',
                epic: 'border-t-rarity-epic',
                legendary: 'border-t-rarity-legendary',
            },
        },
        defaultVariants: { rarity: 'epic' },
    }),
};
