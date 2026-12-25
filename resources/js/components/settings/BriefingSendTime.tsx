import { Clock } from 'lucide-react';

import SettingsRow from '@/components/ui/SettingsRow';
import { cn } from '@/lib/cn';
import { snapToSlot } from '@/lib/settingsDraft';
import { inputVariants } from '@/lib/variants';

function minuteToClock(minute: number | null): string {
    if (minute === null) {
        return '';
    }

    const pad = (part: number) => part.toString().padStart(2, '0');

    return `${pad(Math.floor(minute / 60))}:${pad(minute % 60)}`;
}

function clockToMinute(clock: string): number | null {
    return clock === ''
        ? null
        : Number(clock.slice(0, 2)) * 60 + Number(clock.slice(3, 5));
}

/** Snaps to the quarter hour once the field is left, so a half-typed time is not rewritten. */
export default function BriefingSendTime({
    minute,
    disabled,
    problem,
    onChange,
}: Readonly<{
    minute: number | null;
    disabled: boolean;
    /** Why the server would refuse this time, or null when it is fine. */
    problem: string | null;
    onChange: (minute: number | null) => void;
}>) {
    return (
        <SettingsRow
            icon={Clock}
            label="send at"
            description="empty = follows your runs"
            control={
                <span className="flex shrink-0 items-center gap-2">
                    {minute !== null && (
                        <button
                            type="button"
                            disabled={disabled}
                            onClick={() => onChange(null)}
                            className="focus-ring rounded-sm font-sans text-xs text-text-2 underline-offset-2 hover:underline disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            clear
                        </button>
                    )}
                    <input
                        type="time"
                        step={900}
                        aria-label="send the morning briefing at"
                        aria-invalid={problem === null ? undefined : true}
                        value={minuteToClock(minute)}
                        disabled={disabled}
                        onChange={(event) =>
                            onChange(clockToMinute(event.target.value))
                        }
                        onBlur={() => {
                            const snapped = snapToSlot(minute);
                            if (snapped !== minute) {
                                onChange(snapped);
                            }
                        }}
                        className={cn(
                            inputVariants({ size: 'sm' }),
                            'w-auto tabular-nums disabled:cursor-not-allowed disabled:opacity-50',
                        )}
                    />
                </span>
            }
        >
            {problem !== null && (
                <p
                    role="alert"
                    className="type-label text-right text-ember-ink"
                >
                    {problem}
                </p>
            )}
        </SettingsRow>
    );
}
