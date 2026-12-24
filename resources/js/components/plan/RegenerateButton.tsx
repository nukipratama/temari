import { router } from '@inertiajs/react';
import { Clock, RefreshCw } from 'lucide-react';
import { useState } from 'react';

import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { useCooldownCountdown } from '@/hooks/useCooldownCountdown';
import { cn } from '@/lib/cn';
import { formatDurationHMS } from '@/lib/pace';

interface RegenerateButtonProps {
    /** Seconds left before Regenerate may run again, or null when it's free to click. */
    cooldownSeconds: number | null;
    /** The page's one call to action, while there is no plan yet. */
    primary?: boolean;
}

export default function RegenerateButton({
    cooldownSeconds,
    primary = false,
}: Readonly<RegenerateButtonProps>) {
    const [regenerating, setRegenerating] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const cooldown = useCooldownCountdown(cooldownSeconds);
    const cooling = cooldown > 0;

    const regenerate = () => {
        setConfirming(false);
        router.post(
            '/plan/regenerate',
            {},
            {
                preserveScroll: true,
                onStart: () => setRegenerating(true),
                onFinish: () => setRegenerating(false),
            },
        );
    };

    return (
        <>
            <PillButton
                tone={primary ? 'horizon' : 'muted'}
                size={primary ? 'md' : 'xs'}
                className="flex-none"
                onClick={() => setConfirming(true)}
                disabled={regenerating || cooling}
                aria-label={
                    regenerating
                        ? 'replanning'
                        : cooling
                          ? `regenerate, next in ${formatDurationHMS(cooldown)}`
                          : 'regenerate'
                }
            >
                <Icon
                    icon={cooling ? Clock : RefreshCw}
                    className={cn('size-3.5', regenerating && 'animate-spin')}
                    aria-hidden
                />
                <span aria-hidden>
                    {cooling ? formatDurationHMS(cooldown) : 'regenerate'}
                </span>
            </PillButton>
            <TemariNudgeModal
                open={confirming}
                onClose={() => setConfirming(false)}
                title="replan the weeks ahead?"
                body="i'll rebuild your upcoming sessions from where you are now. sessions you've moved, skipped or already run stay put."
                primaryLabel="replan"
                primaryIcon={RefreshCw}
                onPrimary={regenerate}
            />
        </>
    );
}
