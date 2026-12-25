import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';

import type { Effort } from '@/types/inertia';

import TemariMascot from '@/components/temari/TemariMascot';
import Eyebrow from '@/components/ui/Eyebrow';
import FoldCard from '@/components/ui/FoldCard';
import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { formatDuration } from '@/lib/pace';
import { activityUrl } from '@/lib/routes';

type Relation = 'faster' | 'slower' | 'same' | 'higher' | 'lower';

export interface PastYouDuelGap {
    km: number;
    gap_sec: number;
    label: string;
}

export interface PastYouDuel {
    gaps: PastYouDuelGap[];
    net_gap_sec: number;
    net_label: string;
    compared_km: number;
    footnote: string | null;
}

export interface PastYouMatch {
    days_ago: number;
    pace: { seconds_per_km: number; relation: 'faster' | 'slower' | 'same' };
    time: { seconds: number; relation: 'faster' | 'slower' | 'same' };
    hr: { bpm: number; relation: 'higher' | 'lower' | 'same' } | null;
    direction: 'better' | 'worse' | 'flat';
    past_km: number;
    past_activity_id: number;
    past_name: string | null;
    /** The viewed run's own effort. */
    effort: Effort;
    /** UI-only km-by-km duel; null until both runs' splits are hydrated. */
    duel: PastYouDuel | null;
}

/** Widest gap a bar visually maxes out at, so one bad km doesn't blow the scale for the rest. */
const GAP_BAR_CAP_SEC = 30;

function gapBarPct(gapSec: number): number {
    return (Math.min(Math.abs(gapSec), GAP_BAR_CAP_SEC) / GAP_BAR_CAP_SEC) * 50;
}

function gapToneClass(gapSec: number): string {
    if (gapSec === 0) {
        return 'text-text-2';
    }

    return gapSec < 0 ? 'text-leaf-ink' : 'text-ember-ink';
}

/** `same` reads as neutral; otherwise `betterWhen` is the relation that tones green. */
function relationTone(relation: Relation, betterWhen: Relation): string {
    if (relation === 'same') {
        return 'text-text-2';
    }

    return relation === betterWhen ? 'text-leaf-ink' : 'text-citrus-ink';
}

/**
 * You against past you on one row: the pace gap, lime when this run was the
 * better one, and the run it is measured against. A tap opens the rest, km by
 * km. No match means no row, not an empty state.
 *
 * The wording is built from the `relation` words
 * {@see PastYouMatcher::findMatchContext} already computes; this component never
 * re-derives a direction from a raw sign.
 */
export default function PastYouCard({
    match,
    sample = false,
}: Readonly<{
    match: PastYouMatch | null;
    /** Demo numbers for a signed-out visitor: open on arrival, with no run to visit. */
    sample?: boolean;
}>) {
    if (match === null) {
        return null;
    }

    const { pace, hr, time } = match;
    const won = pace.relation === 'faster' && match.direction === 'better';

    return (
        <FoldCard
            title={
                pace.relation === 'same'
                    ? 'dead even'
                    : `${Math.round(pace.seconds_per_km)} sec/km ${pace.relation}`
            }
            detail={`than the same ${match.past_km.toFixed(1)} km, ${match.days_ago} days ago`}
            tone={won ? 'horizon' : 'default'}
            mark={
                won && (
                    <TemariMascot
                        pose="blazing"
                        size={44}
                        faceOnly
                        color="currentColor"
                    />
                )
            }
            findable
            defaultOpen={sample}
        >
            <dl className="grid grid-cols-2 gap-3">
                {hr !== null && (
                    <Delta
                        label="heart rate"
                        value={`${Math.round(hr.bpm)} bpm`}
                        suffix={
                            hr.relation === 'same' ? 'the same' : hr.relation
                        }
                        toneClass={relationTone(hr.relation, 'lower')}
                    />
                )}
                {time.relation !== 'same' && (
                    <Delta
                        label="over the distance"
                        value={formatDuration(Math.round(time.seconds))}
                        suffix={
                            time.relation === 'faster' ? 'quicker' : 'slower'
                        }
                        toneClass={relationTone(time.relation, 'faster')}
                    />
                )}
            </dl>

            {match.duel !== null && <DuelSection duel={match.duel} />}

            {!sample && (
                <Link
                    href={activityUrl({ activity_id: match.past_activity_id })}
                    className="type-label pressable focus-ring hit-area mt-4 inline-flex items-center gap-1 rounded-xs text-icon-accent"
                >
                    view {match.past_name ?? 'that run'}
                    <Icon
                        icon={ArrowRight}
                        width={14}
                        height={14}
                        aria-hidden
                    />
                </Link>
            )}
        </FoldCard>
    );
}

function DuelSection({ duel }: Readonly<{ duel: PastYouDuel }>) {
    return (
        <div className="mt-4 border-t border-border pt-3">
            <Eyebrow as="h3" token="small" tone="ink-2">
                Km by km
            </Eyebrow>
            <ul className="mt-2 space-y-1.5">
                {duel.gaps.map((gap) => (
                    <li key={gap.km} className="flex items-center gap-2">
                        <span className="w-4 shrink-0 text-label-micro text-text-3">
                            {gap.km}
                        </span>
                        <div className="relative h-2 flex-1">
                            <div
                                className="absolute inset-y-0 left-1/2 w-px bg-border-strong"
                                aria-hidden
                            />
                            {gap.gap_sec < 0 && (
                                <div
                                    className="absolute inset-y-0 left-1/2 rounded-r-sm bg-leaf"
                                    style={{
                                        width: `${gapBarPct(gap.gap_sec)}%`,
                                    }}
                                    aria-hidden
                                />
                            )}
                            {gap.gap_sec > 0 && (
                                <div
                                    className="absolute inset-y-0 right-1/2 rounded-l-sm bg-ember"
                                    style={{
                                        width: `${gapBarPct(gap.gap_sec)}%`,
                                    }}
                                    aria-hidden
                                />
                            )}
                        </div>
                        <span
                            className={cn(
                                'w-12 shrink-0 text-right text-xs font-bold tabular-nums',
                                gapToneClass(gap.gap_sec),
                            )}
                        >
                            {gap.label}
                        </span>
                    </li>
                ))}
            </ul>
            <p className="mt-2 flex items-center justify-between">
                <span className="font-sans text-label-micro text-text-3">
                    Net over {duel.compared_km} km
                </span>
                <span
                    className={cn(
                        'text-xs font-bold tabular-nums',
                        gapToneClass(duel.net_gap_sec),
                    )}
                >
                    {duel.net_label}
                </span>
            </p>
            {duel.footnote !== null && (
                <p className="mt-1 font-sans text-label-micro text-text-3">
                    {duel.footnote}
                </p>
            )}
        </div>
    );
}

function Delta({
    label,
    value,
    suffix,
    toneClass,
}: Readonly<{
    label: string;
    value: string;
    suffix: string;
    toneClass: string;
}>) {
    return (
        <div>
            <dt className="text-label-micro text-text-3">{label}</dt>
            <dd
                className={cn(
                    'mt-1 font-sans text-sm font-bold tabular-nums',
                    toneClass,
                )}
            >
                {value} {suffix}
            </dd>
        </div>
    );
}
