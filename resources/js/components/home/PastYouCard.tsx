import { ChevronDown } from 'lucide-react';

import type { PastYouTrend } from '@/types/inertia';

import EvidenceList from '@/components/home/EvidenceList';
import { Card } from '@/components/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Icon } from '@/components/ui/Icon';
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
    const line = (
        <span className="min-w-0 flex-1">
            <span className="type-title block text-balance">
                {verdictScore(trend)}
            </span>
            <span className="type-label mt-0.5 block text-text-2">
                {judged ? 'against the same runs from before' : support}
            </span>
        </span>
    );

    if (trend.comparisons.length === 0) {
        return (
            <Card>
                <h2>{line}</h2>
            </Card>
        );
    }

    return (
        <Card padding="none">
            <Collapsible>
                <h2>
                    <CollapsibleTrigger className="group pad-card pressable focus-ring flex w-full items-center gap-3 rounded-panel text-left transition-colors hover:bg-muted">
                        {line}
                        <Icon
                            icon={ChevronDown}
                            width={20}
                            height={20}
                            aria-hidden
                            className="flex-none transition-transform group-data-[panel-open]:rotate-180 motion-reduce:transition-none"
                        />
                    </CollapsibleTrigger>
                </h2>
                <CollapsibleContent className="px-(--pad-card) pb-(--pad-card)">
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
                </CollapsibleContent>
            </Collapsible>
        </Card>
    );
}
