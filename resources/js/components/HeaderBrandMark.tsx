import TemariMark from '@/components/TemariMark';
import { cn } from '@/lib/cn';

interface HeaderBrandMarkProps {
    className?: string;
    /** Extra classes on the wordmark span — lets a cramped host (e.g. the mobile top bar) hide it responsively. */
    wordmarkClassName?: string;
}

/**
 * The top bar's brand mark: the ring glyph plus a lowercase wordmark, in the
 * colors `.top-bar` gives them.
 */
export default function HeaderBrandMark({
    className,
    wordmarkClassName,
}: Readonly<HeaderBrandMarkProps>) {
    return (
        <div className={cn('flex items-center gap-2', className)}>
            <TemariMark
                size={22}
                color="currentColor"
                outerColor="var(--bar-mark)"
                className="shrink-0"
            />
            <span
                className={cn(
                    'text-sm leading-none font-extrabold tracking-tight',
                    wordmarkClassName,
                )}
            >
                temari
            </span>
        </div>
    );
}
