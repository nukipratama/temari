import { ChevronRight } from 'lucide-react';
import { useState } from 'react';

import type { WeekSize } from '@/types/inertia';

import { Icon } from '@/components/ui/Icon';
import { tapIsland } from '@/lib/lazyIsland';

const WeekSizeSheet = tapIsland(() => import('./WeekSizeSheet'));

/**
 * Why this week is the size it is, in one line. A tap opens the numbers
 * behind it: the level the plan is built on, the limits that bind this week
 * and what makes the plan grow. Only the line is on the first-paint path;
 * the sheet arrives with the first tap.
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
            <WeekSizeSheet
                asked={open}
                onDownloadFailed={() => setOpen(false)}
                weekSize={weekSize}
                open={open}
                onOpenChange={setOpen}
            />
        </>
    );
}
