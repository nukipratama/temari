import type { VariantProps } from 'class-variance-authority';

import { type ElementType, type ReactNode } from 'react';

import MonoDigits from '@/components/ui/MonoDigits';
import { cn } from '@/lib/cn';
import { eyebrowVariants } from '@/lib/variants';

type EyebrowTag = 'div' | 'span' | 'h2' | 'h3' | 'dt' | 'footer';

interface EyebrowProps extends VariantProps<typeof eyebrowVariants> {
    token: 'micro' | 'small' | 'hero';
    as?: EyebrowTag;
    children: ReactNode;
    className?: string;
}

export default function Eyebrow({
    as,
    kind,
    token,
    tone,
    className,
    children,
}: Readonly<EyebrowProps>) {
    const Tag = (as ?? 'div') as ElementType;

    return (
        <Tag className={cn(eyebrowVariants({ kind, token, tone }), className)}>
            {kind === 'caption' ? (
                children
            ) : (
                <MonoDigits>{children}</MonoDigits>
            )}
        </Tag>
    );
}
