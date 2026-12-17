import type { ComponentProps } from 'react';

import { LazyLine } from '@/components/collection/LazyLineChart';
import DownloadNotice from '@/components/ui/DownloadNotice';
import Skeleton from '@/components/ui/Skeleton';
import { useAfterPaint } from '@/hooks/useAfterPaint';

export default function DeferredLine(props: ComponentProps<typeof LazyLine>) {
    const ready = useAfterPaint();
    const fallback = <Skeleton className="h-full w-full rounded-lg" />;

    return ready ? (
        <LazyLine
            fallback={fallback}
            missing={(state) => (
                <DownloadNotice
                    what="the chart"
                    {...state}
                    className="h-full"
                />
            )}
            {...props}
        />
    ) : (
        fallback
    );
}
