import type { ReactNode } from 'react';

import { cn } from '@/lib/cn';

interface PageHeroProps {
    /** Italicize the whole headline (Temari-voice register). Default false —
     *  compose an inline <em>/<span> in children for partial emphasis instead. */
    italic?: boolean;
    className?: string;
    /** Full headline content — line breaks and inline emphasis are
     *  caller-composed so each page keeps its own top-fold shape. */
    children: ReactNode;
}

/**
 * The shared headline top-fold shell used across page headers, set in the
 * Temari-voice quote register. Headline markup is fully caller-composed as
 * children.
 */
export default function PageHero({
    italic = false,
    className,
    children,
}: Readonly<PageHeroProps>) {
    return (
        <div className={className}>
            <h1
                className={cn(
                    'font-serif text-quote-lg',
                    italic && 'italic',
                    'text-foreground',
                )}
            >
                {children}
            </h1>
        </div>
    );
}
