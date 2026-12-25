import { useMemo } from 'react';

import type { ShareCardTarget } from '@/components/card/ShareCardModal';
import type { CardFactsPayload } from '@/lib/card/types';
import type {
    ActivityDetail,
    CardEdition,
    Mood,
    RunCard,
    StoryLine,
    StreamSummary,
} from '@/types/inertia';

import { paceSecPerKm } from '@/lib/pace';
import { cardPropsFromDetail } from '@/lib/runcard';

/** The run's RunCard, enriched with the facts/edition/share fields this page's
 *  card section needs (see RunController::cardPayload). */
export type RunCardDetail = Omit<RunCard, 'activity' | 'edition'> & {
    edition: CardEdition | null;
    facts: CardFactsPayload;
    public_share_url: string;
};

interface UseRunShowArgs {
    detail: ActivityDetail;
    card: RunCardDetail | null;
    storyLine: StoryLine | null;
    moodFallback: Mood;
}

export function useRunShow({
    detail,
    card,
    storyLine,
    moodFallback,
}: UseRunShowArgs) {
    const summary: StreamSummary = detail.stream_summary ?? {};
    const perKm = summary.per_km ?? [];
    const laps = summary.laps ?? [];
    const partialSplit = summary.partial_split ?? null;

    const mood: Mood = storyLine?.mood ?? moodFallback;

    const paceSec = paceSecPerKm(detail.elapsed_time, detail.distance);
    const hr =
        detail.average_heartrate != null
            ? Math.round(detail.average_heartrate)
            : null;
    const cardProps = useMemo(() => cardPropsFromDetail(detail), [detail]);

    const shareData: ShareCardTarget | null = useMemo(
        () =>
            card === null
                ? null
                : {
                      name: card.special_move,
                      facts: card.facts,
                      shareUrl: card.public_share_url,
                      quote: card.facts.flavor,
                  },
        [card],
    );

    return {
        summary,
        perKm,
        laps,
        partialSplit,
        mood,
        paceSec,
        hr,
        cardProps,
        shareData,
    };
}
