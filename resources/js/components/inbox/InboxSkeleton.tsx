import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import PageHero from '@/components/ui/PageHero';
import { SkeletonRows } from '@/components/ui/Skeleton';

export default function InboxSkeleton() {
    return (
        <PageContainer reveal={false} className="flex flex-col gap-4">
            <PageHero size="quote-lg" italic>
                everything i told you, still here.
            </PageHero>
            <Card>
                <SkeletonRows count={5} />
            </Card>
        </PageContainer>
    );
}
