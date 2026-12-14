import { Head, useForm } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowUpDown,
    CalendarCheck,
    ChevronDown,
    CirclePlay,
    CircleQuestionMark,
    ScanSearch,
    Trophy,
} from 'lucide-react';
import { Suspense, useId, useState } from 'react';

import BrandMark from '@/components/BrandMark';
import { Card } from '@/components/ui/card';
import Eyebrow from '@/components/ui/Eyebrow';
import { Icon, IconComponent, StravaIcon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { useSharedProps } from '@/hooks/useSharedProps';
import { bareLayout } from '@/layouts/BareShell';
import { cn } from '@/lib/cn';
import { lazyIsland } from '@/lib/lazyIsland';
import { pillButtonVariants } from '@/lib/variants';

// Lazy: the card and its rarity chrome are the heaviest thing on this route
// and sit below the fold, so they stay out of its entry-chunk budget.
const RunCardMini = lazyIsland(() => import('@/components/card/RunCardMini'));

interface CopyBlock {
    headline: string;
    points: string[];
}

interface LoginProps {
    authStravaUrl: string;
    /** Deep link to return to after login (sanitized same-host path), or null. */
    from?: string | null;
    dataUse?: CopyBlock;
    trainingDisclaimer?: { headline: string; text: string };
}

interface WhyItem {
    icon: IconComponent;
    label: string;
    desc: string;
}

const WHY_FAIR: ReadonlyArray<WhyItem> = [
    {
        icon: ScanSearch,
        label: 'fair matches only',
        desc: 'same pace band, comparable distance, recent history',
    },
    {
        icon: ArrowUpDown,
        label: 'reads the gap, not the vibe',
        desc: 'pace and heart rate, together',
    },
    {
        icon: CircleQuestionMark,
        label: 'says when it cannot tell',
        desc: 'no trend gets invented to fill the space',
    },
];

const WHY_GET: ReadonlyArray<WhyItem> = [
    {
        icon: CalendarCheck,
        label: 'a plan that answers to your week',
        desc: 'built from the volume you actually ran',
    },
    {
        icon: Trophy,
        label: 'records and recaps',
        desc: 'your PRs, your weeks, your months',
    },
];

// Plain anchors, not Inertia <Link>: these are the pages a stranger reads
// before deciding to connect a Strava account, so they must survive the SPA
// runtime failing to boot at all.
const LEGAL_LINKS: ReadonlyArray<{ href: string; label: string }> = [
    { href: '/terms', label: 'terms' },
    { href: '/privacy', label: 'privacy' },
    { href: '/training-disclaimer', label: 'training disclaimer' },
];

const HERO_GRADIENT =
    'linear-gradient(180deg, var(--color-sky-deep) 0%, var(--color-sky) 40%, oklch(42% 0.06 126) 100%)';

const HERO_GLOW =
    'radial-gradient(circle, color-mix(in oklab, var(--color-horizon) 30%, transparent) 0%, color-mix(in oklab, var(--color-horizon) 15%, transparent) 30%, transparent 60%)';

export default function Login({
    authStravaUrl,
    from = null,
    dataUse,
    trainingDisclaimer,
}: Readonly<LoginProps>) {
    const { demoLoginEnabled } = useSharedProps();
    const demoForm = useForm({ from });
    const submitDemo = () => demoForm.post('/auth/demo');

    const stravaUrl = from
        ? `${authStravaUrl}?from=${encodeURIComponent(from)}`
        : authStravaUrl;

    return (
        <>
            <Head title="Temari · You vs Past You" />

            <Hero />

            <ConnectPanel
                authStravaUrl={stravaUrl}
                demoLoginEnabled={demoLoginEnabled}
                onSubmitDemo={submitDemo}
                demoPending={demoForm.processing}
            />

            <div className="px-4.5 pt-6.5 pb-2 min-[900px]:mx-auto min-[900px]:max-w-column min-[1280px]:max-w-column-wide min-[900px]:px-6 min-[900px]:pt-11">
                <Eyebrow
                    as="h2"
                    token="micro"
                    className="mb-2.5 text-foreground"
                >
                    Why the comparison is fair
                </Eyebrow>
                <WhyList
                    items={WHY_FAIR}
                    wideClassName="min-[900px]:grid min-[900px]:grid-cols-3"
                />

                <Eyebrow
                    as="h2"
                    token="micro"
                    className="mb-2.5 text-foreground"
                >
                    What you get
                </Eyebrow>
                <CardTeaser />
                <WhyList
                    items={WHY_GET}
                    wideClassName="min-[900px]:grid min-[900px]:grid-cols-2"
                />

                <DataUseDisclosure
                    dataUse={dataUse}
                    trainingDisclaimer={trainingDisclaimer}
                />
            </div>

            <footer className="mt-1 border-t border-border px-4.5 pt-1 pb-7 text-center min-[900px]:mx-auto min-[900px]:max-w-column min-[1280px]:max-w-column-wide">
                <nav
                    aria-label="Legal"
                    className="mt-4 mb-2 flex flex-wrap justify-center gap-x-3 gap-y-1"
                >
                    {LEGAL_LINKS.map((link) => (
                        <a
                            key={link.href}
                            href={link.href}
                            className="focus-ring pressable inline-flex min-h-6 items-center rounded-xs text-xs text-text-2 underline underline-offset-2 hover:text-foreground"
                        >
                            {link.label}
                        </a>
                    ))}
                </nav>
                <p className="text-label-micro text-text-3">
                    temari · your running companion, every step
                </p>
            </footer>
        </>
    );
}

function Hero() {
    return (
        <header
            className="relative overflow-hidden px-5.5 pt-14 pb-6 text-cream min-[900px]:px-0 min-[900px]:pt-16 min-[900px]:pb-9"
            style={{ background: HERO_GRADIENT }}
        >
            <span
                aria-hidden
                className="pointer-events-none absolute top-[10%] left-1/2 size-85 -translate-x-1/2 -translate-y-1/2 rounded-full blur-[2px]"
                style={{ background: HERO_GLOW }}
            />

            <div className="relative min-[900px]:mx-auto min-[900px]:max-w-column min-[1280px]:max-w-column-wide min-[900px]:px-6">
                <BrandMark tone="cream" />

                <Eyebrow token="hero" tone="horizon" className="mt-4.5">
                    Running companion
                </Eyebrow>
                <h1 className="mt-2 font-serif text-display-sm font-semibold text-cream italic">
                    you vs
                    <br />
                    <em className="text-horizon italic">past you.</em>
                </h1>

                <p className="mt-2.5 max-w-[32ch] text-sm leading-relaxed text-cream min-[900px]:max-w-[44ch] min-[900px]:text-base">
                    every run gets matched against one you have already done.
                    temari reads the gap and tells you which way it is going.
                </p>
            </div>
        </header>
    );
}

interface ConnectPanelProps {
    authStravaUrl: string;
    demoLoginEnabled: boolean;
    onSubmitDemo: () => void;
    demoPending: boolean;
}

/**
 * A dashed lane below the hero, not a raised panel: this is where a stranger
 * reads the ask and decides. The one place the Strava brand mark appears.
 */
function ConnectPanel({
    authStravaUrl,
    demoLoginEnabled,
    onSubmitDemo,
    demoPending,
}: Readonly<ConnectPanelProps>) {
    return (
        <section className="border-t border-dashed border-border px-4.5 py-6.5 text-foreground min-[900px]:mx-auto min-[900px]:max-w-column min-[1280px]:max-w-column-wide min-[900px]:px-6 min-[900px]:py-9">
            <div className="text-eyebrow-micro text-foreground">
                Start with your history
            </div>
            <p className="mt-1.5 text-xs leading-relaxed text-text-2">
                sign in through Strava. no separate account, no password.
            </p>

            <a
                href={authStravaUrl}
                className={cn(
                    pillButtonVariants({ tone: 'horizon', size: 'md' }),
                    'mt-3.5 w-full justify-center',
                )}
            >
                <Icon icon={StravaIcon} width={16} height={16} aria-hidden />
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
                        width={14}
                        height={14}
                        aria-hidden
                    />
                    try the demo
                </PillButton>
            )}

            <p className="mt-3 text-center text-xs leading-relaxed text-text-2">
                <a
                    href="/privacy"
                    className="focus-ring rounded-xs underline decoration-border-strong underline-offset-2 hover:text-foreground active:opacity-70"
                >
                    read-only · no ads · delete anytime
                </a>
            </p>
        </section>
    );
}

function WhyList({
    items,
    wideClassName,
}: Readonly<{ items: ReadonlyArray<WhyItem>; wideClassName: string }>) {
    return (
        <ul
            className={cn(
                'mb-6 flex flex-col divide-y divide-border',
                'min-[900px]:gap-2.5 min-[900px]:divide-y-0',
                wideClassName,
            )}
        >
            {items.map((item) => (
                <WhyRow key={item.label} {...item} />
            ))}
        </ul>
    );
}

function WhyRow({ icon, label, desc }: Readonly<WhyItem>) {
    return (
        <li className="flex items-center gap-2.5 px-3.5 py-3 min-[900px]:flex-col min-[900px]:items-start min-[900px]:gap-2.5 min-[900px]:p-4">
            <span
                aria-hidden
                className="flex size-7.5 flex-none items-center justify-center rounded-lg bg-horizon/[0.18] text-icon-accent"
            >
                <Icon icon={icon} width={16} height={16} aria-hidden />
            </span>
            <span className="flex flex-col">
                <b className="text-xs leading-tight font-bold text-foreground">
                    {label}
                </b>
                <span className="text-xs leading-tight text-text-2">
                    {desc}
                </span>
            </span>
        </li>
    );
}

function CardTeaser() {
    return (
        <Card className="mb-6 flex items-center gap-3.5">
            <Suspense
                fallback={
                    <div
                        aria-hidden
                        className="skeleton h-[5.25rem] w-[4.875rem] flex-none rounded-sm"
                    />
                }
            >
                <RunCardMini
                    compact
                    name="10K Sunrise"
                    rarity="legendary"
                    mood="blazing"
                    polyline="~s{d@ofekSoRaMcPdMg@b^zFtV?bN{FtVf@b^bPdMnRaMlIqTdHqFfQcAfQcP?g[gQcPgQcAeHqFmIqT"
                    className="shadow-e1"
                />
            </Suspense>
            <p className="text-xs leading-relaxed text-text-2">
                <b className="text-foreground">a card for every run</b>, route,
                pace and mood, collectible and occasionally rare. this is a real
                card, not a mockup.
            </p>
        </Card>
    );
}

/**
 * Native disclosure, deliberately not `ui/collapsible`: that primitive is Base
 * UI backed, and this route's entry-chunk budget (scripts/check-entry-chunks.mjs)
 * has no room for the portal machinery it drags in.
 */
function DataUseDisclosure({
    dataUse,
    trainingDisclaimer,
}: Readonly<Pick<LoginProps, 'dataUse' | 'trainingDisclaimer'>>) {
    const [open, setOpen] = useState(false);
    const panelId = useId();

    if (!dataUse && !trainingDisclaimer) {
        return null;
    }

    return (
        <section className="mb-5.5 overflow-hidden rounded-2xl border border-border bg-card shadow-e1">
            <button
                type="button"
                aria-expanded={open}
                aria-controls={panelId}
                onClick={() => setOpen((wasOpen) => !wasOpen)}
                className="focus-ring pressable group flex w-full items-center justify-between gap-2 px-3.5 py-3.5 text-left text-xs leading-tight text-text-2"
            >
                <span>
                    how your data is used ·{' '}
                    <span className="font-bold text-foreground underline underline-offset-2">
                        details
                    </span>
                </span>
                <Icon
                    icon={ChevronDown}
                    width={18}
                    height={18}
                    aria-hidden
                    className="text-foreground transition-transform group-aria-expanded:rotate-180"
                />
            </button>

            <div
                id={panelId}
                hidden={!open}
                className="flex flex-col gap-2 px-3.5 pb-3.5 text-xs leading-relaxed text-text-2"
            >
                {dataUse && (
                    <div>
                        <b className="block leading-tight text-foreground">
                            what temari stores
                        </b>
                        {dataUse.points.map((point) => (
                            <p key={point} className="mt-1">
                                {point}
                            </p>
                        ))}
                    </div>
                )}

                {trainingDisclaimer && (
                    <div>
                        <b className="block leading-tight text-foreground">
                            before you take its advice
                        </b>
                        <p className="mt-1">{trainingDisclaimer.text}</p>
                        <a
                            href="/training-disclaimer"
                            className="focus-ring pressable mt-1.5 inline-flex min-h-6 items-center gap-1 rounded-xs text-foreground underline underline-offset-2 hover:text-text-2"
                        >
                            read the whole disclaimer
                            <Icon
                                icon={ArrowRight}
                                width={12}
                                height={12}
                                aria-hidden
                            />
                        </a>
                    </div>
                )}
            </div>
        </section>
    );
}

Login.layout = bareLayout;
