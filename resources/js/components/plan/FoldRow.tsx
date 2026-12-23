import type { ReactNode } from 'react';

import { ChevronDown } from 'lucide-react';
import { useId, useState } from 'react';

import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';

/** A full-width line that says what is behind it and opens it in place. */
export default function FoldRow({
    title,
    detail,
    aside,
    className,
    children,
}: Readonly<{
    title: string;
    /** A second line under the title. */
    detail?: ReactNode;
    /** What stands at the right edge, before the chevron. */
    aside?: ReactNode;
    className?: string;
    children: ReactNode;
}>) {
    const [open, setOpen] = useState(false);
    const contentId = useId();

    return (
        <div className={className}>
            <button
                type="button"
                aria-expanded={open}
                aria-controls={contentId}
                onClick={() => setOpen((was) => !was)}
                className="pressable focus-ring flex min-h-11 w-full items-center gap-3 rounded-xs text-left"
            >
                <span className="min-w-0 flex-1">
                    <span className="type-body block font-bold">{title}</span>
                    {detail && (
                        <span className="type-label block text-text-2">
                            {detail}
                        </span>
                    )}
                </span>
                {aside && (
                    <span className="type-label flex-none text-text-2">
                        {aside}
                    </span>
                )}
                <Icon
                    icon={ChevronDown}
                    className={cn(
                        'size-4 flex-none text-text-2 transition-transform duration-200 motion-reduce:transition-none',
                        open && 'rotate-180',
                    )}
                    aria-hidden
                />
            </button>
            {open && (
                <div id={contentId} className="mt-3">
                    {children}
                </div>
            )}
        </div>
    );
}
