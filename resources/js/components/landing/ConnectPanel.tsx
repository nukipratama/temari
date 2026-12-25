import { CirclePlay } from 'lucide-react';

import { Icon, StravaIcon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { cn } from '@/lib/cn';
import { pillButtonVariants } from '@/lib/variants';

interface ConnectPanelProps {
    title: string;
    text: string;
    authStravaUrl: string;
    demoLoginEnabled: boolean;
    onSubmitDemo: () => void;
    demoPending: boolean;
}

/** The ask, on a neutral block: the one place the page shows the Strava mark. */
export default function ConnectPanel({
    title,
    text,
    authStravaUrl,
    demoLoginEnabled,
    onSubmitDemo,
    demoPending,
}: Readonly<ConnectPanelProps>) {
    return (
        <section className="rounded-panel bg-secondary px-5 py-4 text-foreground min-[900px]:grid min-[900px]:grid-cols-2 min-[900px]:items-center min-[900px]:gap-x-10 min-[900px]:px-6 min-[900px]:py-5">
            <div>
                <h2 className="type-title">{title}</h2>
                <p className="type-body mt-1 text-text-2">{text}</p>
            </div>
            <div className="mt-3 min-[900px]:mt-0">
                <a
                    href={authStravaUrl}
                    className={cn(
                        pillButtonVariants({ tone: 'horizon', size: 'md' }),
                        'w-full justify-center',
                    )}
                >
                    <Icon
                        icon={StravaIcon}
                        width={16}
                        height={16}
                        aria-hidden
                    />
                    connect with Strava
                </a>
                {demoLoginEnabled && (
                    <PillButton
                        tone="ghost"
                        onClick={onSubmitDemo}
                        disabled={demoPending}
                        className="mt-2.5 w-full justify-center"
                    >
                        <Icon
                            icon={CirclePlay}
                            width={16}
                            height={16}
                            aria-hidden
                        />
                        try the demo
                    </PillButton>
                )}
                <p className="type-label mt-2.5 text-center text-text-2">
                    <a
                        href="/privacy"
                        className="focus-ring hit-area rounded-xs underline decoration-border-strong underline-offset-2 hover:text-foreground active:opacity-70"
                    >
                        read-only · no ads · delete anytime
                    </a>
                </p>
            </div>
        </section>
    );
}
