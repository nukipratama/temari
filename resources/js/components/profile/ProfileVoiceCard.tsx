import { useId, useState } from 'react';

import type { AnalysisPayload } from '@/types/inertia';

import AnalysisStatus, {
    rendersNothing,
} from '@/components/temari/AnalysisStatus';
import FoldToggle from '@/components/temari/FoldToggle';
import { Card } from '@/components/ui/card';
import { renderBold, stripEdgeQuotes } from '@/lib/richText';

function leadSentence(text: string): readonly [string, string] {
    const match = /^(.+?[.!?])\s+(.*)$/s.exec(text);
    const lead = match?.[1];
    const rest = match?.[2];
    return lead !== undefined && rest !== undefined ? [lead, rest] : [text, ''];
}

function ProfileVoice({ text }: Readonly<{ text: string }>) {
    const [lead, rest] = leadSentence(stripEdgeQuotes(text));
    const [expanded, setExpanded] = useState(false);
    const restId = useId();

    return (
        <>
            <p className="type-voice">{renderBold(lead)}</p>
            {rest !== '' && (
                <>
                    <p
                        id={restId}
                        hidden={!expanded}
                        className="type-body mt-3 max-w-prose"
                    >
                        {renderBold(rest)}
                    </p>
                    <FoldToggle
                        expanded={expanded}
                        onClick={() => setExpanded((open) => !open)}
                        controls={restId}
                        className="hit-area mt-3"
                    />
                </>
            )}
        </>
    );
}

/** Temari's read on the athlete: her first sentence, and the rest behind a tap. */
export default function ProfileVoiceCard({
    analysis,
}: Readonly<{ analysis: AnalysisPayload }>) {
    if (rendersNothing(analysis.status, analysis.content)) {
        return null;
    }

    return (
        <Card>
            <h2 className="sr-only">what temari says about you</h2>
            <AnalysisStatus
                analysis={analysis}
                inertiaReloadProps={['profileVoice']}
                renderContent={(text) => <ProfileVoice text={text} />}
            />
        </Card>
    );
}
