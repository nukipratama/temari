import RecapStory, {
    type RecapStoryProps,
} from '@/components/history/RecapStory';
import FoldCard from '@/components/ui/FoldCard';

interface RecapCardProps extends RecapStoryProps {
    title: string;
    /** The one fact worth reading before opening it, which the open story repeats. */
    detail?: string;
    defaultOpen?: boolean;
}

/** A week's or a month's recap as one row, with the story behind a tap. */
export default function RecapCard({
    title,
    detail,
    defaultOpen,
    ...story
}: Readonly<RecapCardProps>) {
    return (
        <FoldCard
            title={title}
            detail={
                detail && (
                    <span className="group-data-[panel-open]:hidden">
                        {detail}
                    </span>
                )
            }
            defaultOpen={defaultOpen}
        >
            <div className="pt-2">
                <RecapStory {...story} />
            </div>
        </FoldCard>
    );
}
