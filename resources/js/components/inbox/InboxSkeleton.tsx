import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import PageTitle from '@/components/ui/PageTitle';
import { SkeletonRows } from '@/components/ui/Skeleton';

export default function InboxSkeleton() {
    return (
        <PageContainer reveal={false} className="flex flex-col gap-4">
            <PageTitle>inbox</PageTitle>
            <Card>
                <SkeletonRows count={5} />
            </Card>
        </PageContainer>
    );
}
