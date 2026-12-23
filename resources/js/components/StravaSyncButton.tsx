import { router } from '@inertiajs/react';
import { LoaderCircle, RefreshCw } from 'lucide-react';
import { useState } from 'react';

import type { StravaSyncState } from '@/types/inertia';

import StravaAction from '@/components/StravaAction';
import { Icon, StravaIcon } from '@/components/ui/Icon';
import { useSharedProps } from '@/hooks/useSharedProps';
import { cn } from '@/lib/cn';
import { tapIsland } from '@/lib/lazyIsland';
import { pillButtonVariants } from '@/lib/variants';

const SyncDemoBlockedModal = tapIsland(
    () => import('@/components/SyncDemoBlockedModal'),
);

interface StravaSyncButtonProps {
    state: StravaSyncState;
    /** Default 'outline'; 'horizon' on a hero's color block. */
    tone?: 'outline' | 'horizon';
    /** Extra classes (e.g. a top margin) merged onto the rendered control. */
    className?: string;
}

/**
 * The state-driven Strava call to action shared by the empty states: a connect
 * link when disconnected/revoked, a "Sync now" button when ready or a previous
 * attempt failed, and nothing while a sync is already in flight. The OAuth
 * redirect is a plain `<a>` (full navigation to an external 302), not an
 * Inertia visit.
 *
 * The "Sync now" branch is wrapped in {@link StravaAction}; the connect link is
 * not, since OAuth still completes while the kill-switch is off.
 */
export default function StravaSyncButton({
    state,
    tone = 'outline',
    className,
}: Readonly<StravaSyncButtonProps>) {
    const [pending, setPending] = useState(false);
    const isDemo = useSharedProps().auth.user?.is_demo ?? false;
    const [demoBlocked, setDemoBlocked] = useState(false);

    if (state === 'disconnected' || state === 'revoked') {
        return (
            <a
                href="/auth/strava/redirect"
                className={cn(
                    pillButtonVariants({ tone, size: 'md' }),
                    className,
                )}
            >
                <Icon icon={StravaIcon} width={16} height={16} aria-hidden />
                {state === 'revoked' ? 'reconnect' : 'connect Strava'}
            </a>
        );
    }

    if (state === 'ready' || state === 'failed') {
        return (
            <StravaAction>
                <button
                    type="button"
                    onClick={() =>
                        isDemo
                            ? setDemoBlocked(true)
                            : router.post(
                                  '/strava/sync',
                                  {},
                                  {
                                      preserveScroll: true,
                                      onStart: () => setPending(true),
                                      onFinish: () => setPending(false),
                                  },
                              )
                    }
                    disabled={pending}
                    className={cn(
                        pillButtonVariants({ tone, size: 'md' }),
                        className,
                    )}
                >
                    <Icon
                        icon={pending ? LoaderCircle : RefreshCw}
                        width={16}
                        height={16}
                        aria-hidden
                        className={cn(
                            tone === 'outline' && 'text-text-3',
                            pending && 'animate-spin',
                        )}
                    />
                    {pending ? 'syncing…' : 'sync now'}
                </button>
                {isDemo && (
                    <SyncDemoBlockedModal
                        asked={demoBlocked}
                        onDownloadFailed={() => setDemoBlocked(false)}
                        open={demoBlocked}
                        onClose={() => setDemoBlocked(false)}
                    />
                )}
            </StravaAction>
        );
    }

    return null;
}
