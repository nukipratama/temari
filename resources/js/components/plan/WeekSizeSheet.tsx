import type { WeekSize } from '@/types/inertia';

import Sheet from '@/components/ui/Sheet';

/** The numbers behind {@link WeekSizeLine}, each with what it means for this week. */
export default function WeekSizeSheet({
    weekSize,
    open,
    onOpenChange,
}: Readonly<{
    weekSize: WeekSize;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}>) {
    return (
        <Sheet
            open={open}
            onOpenChange={onOpenChange}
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
                        <dd className="text-sm font-semibold text-foreground tabular-nums">
                            {fact.value}
                        </dd>
                        <dd className="mt-0.5 w-full text-xs leading-relaxed text-text-2">
                            {fact.note}
                        </dd>
                    </div>
                ))}
            </dl>
        </Sheet>
    );
}
