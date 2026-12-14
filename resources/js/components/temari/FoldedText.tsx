import { ChevronDown } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';

import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { leadingSentences } from '@/lib/richText';

interface FoldToggleProps {
    expanded: boolean;
    onClick: () => void;
    more?: string;
    less?: string;
    controls?: string;
    className?: string;
}

export function FoldToggle({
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

interface FoldedTextProps {
    text: string;
    sentences: number;
    render: (text: string) => ReactNode;
    className?: string;
}

/**
 * Narration folded after its first `sentences` sentences behind a `read more`
 * that expands in place. Every mount starts folded; text with no more
 * sentences than that shows whole, with no toggle.
 */
export default function FoldedText({
    text,
    sentences,
    render,
    className,
}: Readonly<FoldedTextProps>) {
    const [expanded, setExpanded] = useState(false);
    const textId = useId();
    const lead = leadingSentences(text, sentences);
    const folds = lead.length < text.trim().length;

    return (
        <>
            <p id={textId} className={className}>
                {render(folds && !expanded ? lead : text)}
            </p>
            {folds && (
                <FoldToggle
                    expanded={expanded}
                    onClick={() => setExpanded((open) => !open)}
                    controls={textId}
                    className="mt-1.5"
                />
            )}
        </>
    );
}
