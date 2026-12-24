interface TemariMarkProps {
    size?: number;
    /** Inner arc colour. Flip to cream when the mark sits on a dark surface. */
    color?: string;
    /** Outer arc colour, for a surface too close to lime to carry it. */
    outerColor?: string;
    className?: string;
}

/** The mark's two arcs in its 100-unit box, shared with the share-card renderer. */
export const MARK_ARCS = {
    outer: 'M50 12.5 A37.5 37.5 0 1 1 31.25 17.52',
    inner: 'M50 27 A23 23 0 1 1 30.09 61.5',
} as const;

export const MARK_STROKE_WIDTH = 11;

/**
 * The brand mark: two nested open arcs, the outer one on horizon by default. Ported from
 * the frozen prototype's
 * {@link ../../brand/prototype/src/components/rack/TemariMark.tsx TemariMark}.
 *
 * This is the app's single brand mark: the shell header, the wordmark lockup,
 * the Card route-glyph fallback and both share-card renderers all draw it.
 */
export default function TemariMark({
    size = 22,
    color = 'var(--color-foreground)',
    outerColor = 'var(--color-horizon)',
    className,
}: Readonly<TemariMarkProps>) {
    return (
        <svg
            aria-hidden
            width={size}
            height={size}
            viewBox="0 0 100 100"
            className={className}
        >
            <g
                fill="none"
                strokeWidth={MARK_STROKE_WIDTH}
                strokeLinecap="round"
            >
                <path stroke={outerColor} d={MARK_ARCS.outer} />
                <path stroke={color} d={MARK_ARCS.inner} />
            </g>
        </svg>
    );
}
