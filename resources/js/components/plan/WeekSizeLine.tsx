import { ChevronRight } from 'lucide-react';
import { useState } from 'react';

import type { WeekSize } from '@/types/inertia';

import { Icon } from '@/components/ui/Icon';
import Sheet from '@/components/ui/Sheet';

/**
 * Why this week is the size it is, in one line. A tap opens the numbers
 * behind it: the level the plan is built on, the limits that bind this week
 * and what makes the plan grow.
 */
export default function WeekSizeLine({
    weekSize,
}: Readonly<{ weekSize: WeekSize }>) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                aria-haspopup="dialog"
                className="pressable focus-ring hit-area flex w-full items-start gap-1.5 text-left text-sm text-text-2 md:w-fit"
            >
                <span className="min-w-0 flex-1">{weekSize.line}</span>
                <Icon
                    icon={ChevronRight}
                    className="mt-0.5 size-4 flex-none text-text-3"
                    aria-hidden
                />
            </button>
            <Sheet
                open={open}
                onOpenChange={setOpen}
                title="why this size"
                centeredFromMd
            >
                <p className="mt-1 text-sm text-text-2">{weekSize.line}</p>
                <dl className="mt-4 divide-y divide-border">
                    {weekSize.facts.map((fact) => (
                        <div
                            key={fact.label}
                            className="flex flex-wrap items-baseline justify-between gap-x-3 py-2.5 first:pt-0 last:pb-0"
                        >
                            <dt className="text-label-micro text-text-2">
                                {fact.label}
                            </dt>
                            <dd className="font-mono text-sm font-semibold text-foreground">
                                {fact.value}
                            </dd>
                            <dd className="mt-0.5 w-full text-xs leading-relaxed text-text-2">
                                {fact.note}
                            </dd>
                        </div>
                    ))}
                </dl>
            </Sheet>
        </>
    );
}
