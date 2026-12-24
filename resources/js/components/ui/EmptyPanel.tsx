import type { ReactNode } from 'react';

import { Card } from '@/components/ui/card';
import { cn } from '@/lib/cn';

interface EmptyPanelProps {
    title: string;
    body?: string;
    action?: ReactNode;
    as?: 'div' | 'section' | 'article' | 'aside' | 'li';
    className?: string;
}

export default function EmptyPanel({
    title,
    body,
    action,
    as: Tag = 'div',
    className,
}: Readonly<EmptyPanelProps>) {
    return (
        <Card
            render={<Tag />}
            tone="empty"
            padding="hero"
            className={cn('text-center', className)}
        >
            <div>
                <p className="text-2xl text-text-2">{title}</p>
                {body && (
                    <p className="mt-2 font-sans text-sm text-text-2">{body}</p>
                )}
                {action}
            </div>
        </Card>
    );
}
