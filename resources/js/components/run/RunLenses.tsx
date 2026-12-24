import { router } from '@inertiajs/react';
import {
    ArrowDown,
    Clock,
    Lightbulb,
    MessageCircle,
    RefreshCw,
} from 'lucide-react';
import { useCallback, useState } from 'react';

import type {
    AnalysisPayload,
    Mood,
    RunClaim,
    SpeechAnalysisPayload,
} from '@/types/inertia';

import AnalysisStatus, {
    rendersNothing,
} from '@/components/temari/AnalysisStatus';
import TemariMascot, { writingPose } from '@/components/temari/TemariMascot';
import Chip from '@/components/ui/Chip';
import Eyebrow from '@/components/ui/Eyebrow';
import FoldCard from '@/components/ui/FoldCard';
import { Icon, IconComponent } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { triggerAnalysis } from '@/hooks/useAnalysisTrigger';
import {
    cooldownAriaLabel,
    useCooldownCountdown,
} from '@/hooks/useCooldownCountdown';
import { useSharedProps } from '@/hooks/useSharedProps';
import { anchorLabel, revealAnchor } from '@/lib/anchors';
import { cn } from '@/lib/cn';
import { formatDurationHMS } from '@/lib/pace';
import { renderBold } from '@/lib/richText';
import { chipVariants } from '@/lib/variants';

interface RunLensesProps {
    mood: Mood;
    /** The post-run story (PostRunSpeech): a headline, a body and its claims once merged, plain text on an old run. */
    story: SpeechAnalysisPayload;
    /** An old run's separate claims block (RunInsight), hidden once the story is merged. */
    insight: AnalysisPayload;
    /**
     * The anchors this page actually draws, from {@link drawnRunAnchors}. A
     * claim whose anchor is not in here gets no control: the narrator validates
     * against readings no component renders.
     */
    drawnAnchors?: ReadonlySet<string>;
    /**
     * This run is the head of the per-activity narration chain (the latest run).
     * Per-activity narration is connected + chained: only the head may
     * regenerate, so the "Reread" control shows on the head only.
     * Historical runs are resume-only via the per-block chain actions.
     */
    isChainHead?: boolean;
    inertiaReloadProps?: string[];
}

const DEFAULT_RELOAD_PROPS = ['speechAnalysis', 'runInsight'];

function rereadLabel(pending: boolean, cooldownRemaining: number): string {
    if (pending) {
        return 'rereading…';
    }
    if (cooldownRemaining > 0) {
        return `next in ${formatDurationHMS(cooldownRemaining)}`;
    }
    return 'reread';
}

function isRunClaim(value: unknown): value is RunClaim {
    if (typeof value !== 'object' || value === null) {
        return false;
    }
    const claim = value as Record<string, unknown>;

    return typeof claim.anchor === 'string' && typeof claim.text === 'string';
}

/**
 * Parse the run-insight block's JSON-encoded claims list. Malformed content
 * (should never happen — the server only ever writes its own JSON) renders
 * as no claims rather than throwing.
 */
function parseClaims(content: string): RunClaim[] {
    try {
        const parsed: unknown = JSON.parse(content);
        return Array.isArray(parsed) ? parsed.filter(isRunClaim) : [];
    } catch {
        return [];
    }
}

function storyHasContent(story: AnalysisPayload): boolean {
    return !rendersNothing(story.status, story.content);
}

function isMergedStory(story: SpeechAnalysisPayload): boolean {
    return (story.title ?? '') !== '' || (story.claims?.length ?? 0) > 0;
}

/**
 * A Done insight whose claims all failed the server-side anchor check decodes
 * to an empty list, which counts as empty like a Pending block.
 */
function insightHasContent(insight: AnalysisPayload): boolean {
    if (rendersNothing(insight.status, insight.content)) {
        return false;
    }
    if (insight.status !== 'done' || insight.content === null) {
        return true;
    }
    return parseClaims(insight.content).length > 0;
}

function ClaimLine({
    claim,
    drawn,
}: Readonly<{ claim: RunClaim; drawn: boolean }>) {
    const label = anchorLabel(claim.anchor);

    return (
        <div className="flex flex-col gap-1.5">
            <p className="narration">{renderBold(claim.text)}</p>
            {(Boolean(claim.value) ||
                Boolean(claim.delta) ||
                (drawn && label !== null)) && (
                <div className="flex flex-wrap items-center gap-1.5">
                    {claim.value && <Chip tone="neutral">{claim.value}</Chip>}
                    {claim.delta && <Chip tone="horizon">{claim.delta}</Chip>}
                    {drawn && label !== null && (
                        <button
                            type="button"
                            onClick={() => revealAnchor(claim.anchor)}
                            aria-label={`Show ${label} on this page`}
                            className={cn(
                                chipVariants({ tone: 'neutral' }),
                                "pressable focus-ring relative transition-colors after:absolute after:-inset-3 after:content-[''] hover:text-foreground",
                            )}
                        >
                            <Icon
                                icon={ArrowDown}
                                width={10}
                                height={10}
                                aria-hidden
                            />
                            {label}
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

function ClaimList({
    claims,
    drawn,
    className,
}: Readonly<{
    claims: RunClaim[];
    drawn: ReadonlySet<string>;
    className?: string;
}>) {
    const seen = new Map<string, number>();
    const keyed = claims.map((claim) => {
        const occurrence = seen.get(claim.anchor) ?? 0;
        seen.set(claim.anchor, occurrence + 1);

        return { claim, key: `${claim.anchor}:${occurrence}` };
    });

    return (
        <div className={cn('flex flex-col gap-2.5', className)}>
            {keyed.map(({ claim, key }) => (
                <ClaimLine
                    key={key}
                    claim={claim}
                    drawn={drawn.has(claim.anchor)}
                />
            ))}
        </div>
    );
}

function LensLabel({
    icon,
    children,
}: Readonly<{ icon: IconComponent; children: string }>) {
    return (
        <div className="mb-2 flex items-center gap-1.5">
            <Icon icon={icon} width={12} height={12} aria-hidden />
            <Eyebrow token="micro" tone="icon-accent" as="h3">
                {children}
            </Eyebrow>
        </div>
    );
}

/**
 * Temari's read of the run: its headline on the row, the whole of it behind a
 * tap. A merged story is one block, its body at prose width then its claims; an
 * old run keeps its two `Analysis` rows, separated by a hairline.
 */
export default function RunLenses({
    mood,
    story,
    insight,
    isChainHead = false,
    inertiaReloadProps = DEFAULT_RELOAD_PROPS,
    drawnAnchors = new Set<string>(),
}: Readonly<RunLensesProps>) {
    const [bulkPending, setBulkPending] = useState(false);
    const paused = useSharedProps().aiPaused ?? false;

    const cooldownRemaining = useCooldownCountdown(
        story.retry_after_seconds ?? null,
    );
    const cooling = cooldownRemaining > 0;
    const merged = isMergedStory(story);
    const showStory = storyHasContent(story);
    const showInsight = !merged && insightHasContent(insight);

    const triggerAll = useCallback(async () => {
        if (bulkPending || cooling) return;
        setBulkPending(true);
        await triggerAnalysis(story).catch(() => undefined);
        router.reload({ only: inertiaReloadProps });
        setBulkPending(false);
    }, [bulkPending, cooling, story, inertiaReloadProps]);

    if (!showStory && !showInsight) {
        return null;
    }

    const headline = story.title ?? '';
    const pose = writingPose(mood, story, showInsight ? insight : undefined);

    return (
        <FoldCard
            title={headline === '' ? 'what temari says' : renderBold(headline)}
            detail={
                headline === '' ? 'the story of this run' : 'what temari says'
            }
            mark={<TemariMascot pose={pose} size={44} />}
            voice={headline !== ''}
            findable
        >
            {showStory && merged && (
                <div className="[&_p]:max-w-prose">
                    <AnalysisStatus
                        analysis={{ ...story, title: null }}
                        inertiaReloadProps={inertiaReloadProps}
                        chained
                        isChainHead={isChainHead}
                        allowReanalyze={!isChainHead}
                        renderContent={(text) => (
                            <p className="narration">{renderBold(text)}</p>
                        )}
                        renderDetails={() =>
                            (story.claims?.length ?? 0) > 0 && (
                                <ClaimList
                                    claims={story.claims ?? []}
                                    drawn={drawnAnchors}
                                    className="mt-3.5 border-t border-border pt-3.5"
                                />
                            )
                        }
                    />
                </div>
            )}

            {showStory && !merged && (
                <>
                    <LensLabel icon={MessageCircle}>
                        This run&apos;s story
                    </LensLabel>
                    <AnalysisStatus
                        analysis={story}
                        inertiaReloadProps={inertiaReloadProps}
                        chained
                        isChainHead={isChainHead}
                        allowReanalyze={!isChainHead}
                        renderContent={(text) => (
                            <p className="narration">{renderBold(text)}</p>
                        )}
                    />
                </>
            )}

            {showInsight && (
                <div
                    className={cn(
                        showStory && 'mt-3.5 border-t border-border pt-3.5',
                    )}
                >
                    <LensLabel icon={Lightbulb}>What stood out</LensLabel>
                    <AnalysisStatus
                        analysis={insight}
                        inertiaReloadProps={inertiaReloadProps}
                        chained
                        isChainHead={isChainHead}
                        allowReanalyze={false}
                        renderContent={(text) => (
                            <ClaimList
                                claims={parseClaims(text)}
                                drawn={drawnAnchors}
                            />
                        )}
                    />
                </div>
            )}

            {/* Regenerate is head-only (chained kind); historical runs
                    resume per-block instead. */}
            {isChainHead && !paused && (
                <div className="mt-3 flex justify-end">
                    <PillButton
                        onClick={() => void triggerAll()}
                        disabled={bulkPending || cooling}
                        aria-label={cooldownAriaLabel(
                            cooldownRemaining,
                            'rereading all',
                        )}
                        tone="muted"
                        size="xs"
                    >
                        <Icon
                            icon={cooling ? Clock : RefreshCw}
                            width={12}
                            height={12}
                            className={cn(bulkPending && 'animate-spin')}
                            aria-hidden
                        />
                        {rereadLabel(bulkPending, cooldownRemaining)}
                    </PillButton>
                </div>
            )}
        </FoldCard>
    );
}
