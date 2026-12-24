import { Head, useForm } from '@inertiajs/react';

import ConnectPanel from '@/components/landing/ConnectPanel';
import DataUse, { type DataUseCopy } from '@/components/landing/DataUse';
import PairHero from '@/components/landing/PairHero';
import { Card } from '@/components/ui/card';
import { useSharedProps } from '@/hooks/useSharedProps';
import { bareLayout } from '@/layouts/BareShell';
import { lazyIsland } from '@/lib/lazyIsland';

const LandingDetails = lazyIsland(
    () => import('@/components/landing/LandingDetails'),
);

interface LoginProps extends DataUseCopy {
    authStravaUrl: string;
    /** Deep link to return to after login (sanitized same-host path), or null. */
    from?: string | null;
}

// Plain anchors, not Inertia <Link>: these are the pages a stranger reads
// before deciding to connect a Strava account, so they must survive the SPA
// runtime failing to boot at all.
const LEGAL_LINKS: ReadonlyArray<{ href: string; label: string }> = [
    { href: '/terms', label: 'terms' },
    { href: '/privacy', label: 'privacy' },
    { href: '/training-disclaimer', label: 'training disclaimer' },
];

export default function Login({
    authStravaUrl,
    from = null,
    dataUse,
    trainingDisclaimer,
}: Readonly<LoginProps>) {
    const { demoLoginEnabled } = useSharedProps();
    const demoForm = useForm({ from });
    const connect = {
        authStravaUrl: from
            ? `${authStravaUrl}?from=${encodeURIComponent(from)}`
            : authStravaUrl,
        demoLoginEnabled,
        onSubmitDemo: () => demoForm.post('/auth/demo'),
        demoPending: demoForm.processing,
    };

    return (
        <>
            <Head title="Temari · You vs Past You" />

            <PairHero />

            <div className="mx-auto w-full px-4 pt-4 min-[900px]:max-w-column min-[900px]:px-6 min-[1280px]:max-w-column-wide">
                <ConnectPanel
                    title="start with your history"
                    text="sign in through Strava. no separate account, no password."
                    {...connect}
                />

                <div className="py-10">
                    <LandingDetails
                        dataUse={dataUse}
                        trainingDisclaimer={trainingDisclaimer}
                        fallback={
                            <div
                                aria-hidden
                                className="skeleton h-160 rounded-panel"
                            />
                        }
                        missing={() => (
                            <Card>
                                <DataUse
                                    dataUse={dataUse}
                                    trainingDisclaimer={trainingDisclaimer}
                                />
                            </Card>
                        )}
                    />
                </div>

                <ConnectPanel
                    title="your past you is already in there"
                    text="connect, and the matching starts from runs you have done."
                    {...connect}
                />
            </div>

            <footer className="px-4 pt-6 pb-7 text-center">
                <nav
                    aria-label="Legal"
                    className="flex flex-wrap justify-center gap-x-5"
                >
                    {LEGAL_LINKS.map((link) => (
                        <a
                            key={link.href}
                            href={link.href}
                            className="type-label focus-ring pressable inline-flex min-h-11 items-center rounded-xs text-text-2 underline underline-offset-2 hover:text-foreground"
                        >
                            {link.label}
                        </a>
                    ))}
                </nav>
                <p className="type-label mt-1 text-text-3">
                    temari · your running companion, every step
                </p>
            </footer>
        </>
    );
}

Login.layout = bareLayout;
