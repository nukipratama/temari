import type { PastYouTrend } from '@/types/inertia';

import EvidenceList from '@/components/home/EvidenceList';
import { Card } from '@/components/ui/card';
import FoldCard from '@/components/ui/FoldCard';
import { verdictHeadline, verdictScore, verdictSupport } from '@/lib/verdict';

/**
 * You against past you, in one line: how many matched runs went which way. A
 * tap opens the call itself, what backs it and the runs it was read from. Too
 * few pairs for a call says so, and still shows the ones it found.
 */
export default function PastYouCard({
    trend,
}: Readonly<{ trend: PastYouTrend }>) {
    const judged = trend.verdict !== 'not_enough_history';
    const support = verdictSupport(trend);
    const title = verdictScore(trend);
    const detail = judged ? 'against the same runs from before' : support;

    if (trend.comparisons.length === 0) {
        return (
            <Card>
                <h2>
                    <span className="type-title block text-balance">
                        {title}
                    </span>
                    <span className="type-label mt-0.5 block text-text-2">
                        {detail}
                    </span>
                </h2>
            </Card>
        );
    }

    return (
        <FoldCard title={title} detail={detail}>
            {judged && (
                <>
                    <p className="type-voice text-pretty">
                        {verdictHeadline(trend)}
                    </p>
                    {support && (
                        <p className="type-body mt-1.5 text-text-2">
                            {support}
                        </p>
                    )}
                    <p className="type-label mt-1.5 text-text-2">
                        {trend.comparisons.length} matched runs, last{' '}
                        {trend.window_days} days
                    </p>
                </>
            )}
            <EvidenceList trend={trend} />
        </FoldCard>
    );
}
