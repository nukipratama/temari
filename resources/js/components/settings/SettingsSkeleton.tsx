import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import PageTitle from '@/components/ui/PageTitle';
import Skeleton, { SkeletonRows } from '@/components/ui/Skeleton';

const CARDS = [
    { name: 'your running', rows: 3 },
    { name: 'the app', rows: 2 },
    { name: 'you', rows: 2 },
];

export default function SettingsSkeleton() {
    return (
        <PageContainer reveal={false} className="flex flex-col gap-4">
            <PageTitle>settings</PageTitle>
            {CARDS.map(({ name, rows }) => (
                <Card key={name}>
                    <Skeleton className="h-6 w-28" />
                    <SkeletonRows count={rows} className="mt-3" />
                </Card>
            ))}
        </PageContainer>
    );
}
