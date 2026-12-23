import type { ReactNode } from 'react';

interface PlanHeadingProps {
    action: ReactNode;
}

export default function PlanHeading({ action }: Readonly<PlanHeadingProps>) {
    return (
        <div className="flex items-center justify-between gap-3">
            <h1 className="font-serif text-quote-lg text-foreground italic">
                the weeks <em className="text-horizon-ink">ahead.</em>
            </h1>
            {action}
        </div>
    );
}
