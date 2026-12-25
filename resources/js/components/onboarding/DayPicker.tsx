import { Flag, Footprints } from 'lucide-react';
import { type ReactElement, type ReactNode } from 'react';

import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';

/**
 * Lays out up to seven days in equal columns, so two rows stay aligned day for
 * day. `connected` joins neighbouring cells with a stepper-style line. Each
 * item must carry its own `key` so its column can reuse it.
 */
export function DayRow({
    items,
    connected = true,
}: Readonly<{ items: ReactElement[]; connected?: boolean }>) {
    return (
        <div className="grid grid-cols-7">
            {items.map((item, index) => (
                <div key={item.key} className="relative flex justify-center">
                    {item}
                    {connected && index < items.length - 1 && (
                        <div
                            aria-hidden
                            className="absolute top-[22px] left-[calc(50%+1rem)] h-0.5 w-[calc(100%-2rem)] rounded-full bg-border-strong"
                        />
                    )}
                </div>
            ))}
        </div>
    );
}

/**
 * A single day toggle. `longRun` is the persisted, already-chosen long-run
 * day (big, filled, flag glyph); `flagCandidate` marks the equally-weighted
 * "tap to make this the long run" state before one is chosen yet.
 */
export function DayCell({
    label,
    active,
    longRun = false,
    flagCandidate = false,
    disabled = false,
    onClick,
}: Readonly<{
    label: string;
    active: boolean;
    longRun?: boolean;
    flagCandidate?: boolean;
    disabled?: boolean;
    onClick: () => void;
}>) {
    let circleSize = 'size-7';
    let circleTone = 'border-border-strong bg-card text-foreground';
    let icon: ReactNode = null;
    if (longRun) {
        circleSize = 'size-10 max-[359px]:size-9';
        circleTone =
            'border-icon-accent bg-icon-accent text-btn-primary-fg ring-4 ring-horizon/20 max-[359px]:ring-2';
        icon = <Icon icon={Flag} width={14} height={14} aria-hidden />;
    } else if (active) {
        circleSize = 'size-8';
        circleTone = 'border-icon-accent bg-horizon/[0.18] text-icon-accent';
        icon = flagCandidate ? (
            <Icon icon={Flag} width={12} height={12} aria-hidden />
        ) : (
            <Icon icon={Footprints} width={12} height={12} aria-hidden />
        );
    }

    return (
        <button
            type="button"
            disabled={disabled}
            onClick={onClick}
            className="pressable focus-ring flex flex-none flex-col items-center gap-1 rounded-xl"
        >
            <span className="flex h-11 items-center justify-center">
                <span
                    className={cn(
                        'flex flex-none items-center justify-center rounded-full border-2',
                        circleSize,
                        circleTone,
                        disabled && 'opacity-40',
                    )}
                >
                    {icon}
                </span>
            </span>
            <span
                className={cn(
                    'text-label-micro',
                    longRun || active ? 'text-icon-accent' : 'text-foreground',
                    disabled && 'opacity-40',
                )}
            >
                {label}
            </span>
        </button>
    );
}
