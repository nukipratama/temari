import { ChevronDown } from 'lucide-react';

import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';

interface FoldToggleProps {
    expanded: boolean;
    onClick: () => void;
    more?: string;
    less?: string;
    controls?: string;
    className?: string;
}

export default function FoldToggle({
    expanded,
    onClick,
    more = 'read more',
    less = 'show less',
    controls,
    className,
}: Readonly<FoldToggleProps>) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-expanded={expanded}
            aria-controls={controls}
            className={cn(
                'focus-ring pressable inline-flex min-h-6 items-center gap-1 rounded-xs text-[0.8125rem] font-semibold text-leaf-ink',
                className,
            )}
        >
            <span>{expanded ? less : more}</span>
            <Icon
                icon={ChevronDown}
                className={cn(
                    'size-3.5 stroke-[2.25] transition-transform duration-200 motion-reduce:transition-none',
                    expanded && 'rotate-180',
                )}
                aria-hidden
            />
        </button>
    );
}
