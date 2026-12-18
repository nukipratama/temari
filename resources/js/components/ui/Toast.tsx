import type { ReactNode } from 'react';

import PillButton from '@/components/ui/PillButton';
import { type ToastAction, useToast } from '@/hooks/useToast';
import { cn } from '@/lib/cn';

const SURFACE =
    'rounded-4xl border border-border bg-popover text-sm font-semibold text-popover-foreground shadow-e2 reveal';

export function ToastMessage({
    action,
    children,
}: Readonly<{ action?: ToastAction; children: ReactNode }>) {
    if (action === undefined) {
        return (
            <p className={cn(SURFACE, 'px-4 py-2.5 text-center')}>{children}</p>
        );
    }

    return (
        <div
            className={cn(
                SURFACE,
                'pointer-events-auto flex items-center gap-3 py-1.5 pr-1.5 pl-4',
            )}
        >
            <p>{children}</p>
            <PillButton
                tone="sky"
                size="sm"
                className="min-h-11 flex-none"
                onClick={action.onPress}
            >
                {action.label}
            </PillButton>
        </div>
    );
}

/**
 * The shell's one toast, for actions that would otherwise say nothing back.
 * The live region stays mounted so a screen reader hears each new message;
 * above the nav it clears the pill's own safe-area offset plus its height.
 */
export default function Toaster({ aboveNav }: Readonly<{ aboveNav: boolean }>) {
    const toast = useToast();

    return (
        <div
            role="status"
            aria-live="polite"
            className={cn(
                'pointer-events-none fixed inset-x-0 z-40 flex justify-center pl-[max(0.875rem,env(safe-area-inset-left))] pr-[max(0.875rem,env(safe-area-inset-right))]',
                aboveNav
                    ? 'bottom-[calc(max(0.875rem,calc(env(safe-area-inset-bottom)+0.25rem))+4rem)]'
                    : 'bottom-[max(0.875rem,calc(env(safe-area-inset-bottom)+0.25rem))]',
            )}
        >
            {toast !== null && (
                <ToastMessage key={toast.id} action={toast.action}>
                    {toast.message}
                </ToastMessage>
            )}
        </div>
    );
}
