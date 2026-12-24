import type { ReactNode } from 'react';

import { ChevronDown } from 'lucide-react';
import { useState } from 'react';

import { Card } from '@/components/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';

interface FoldCardProps {
    title: ReactNode;
    /** The one fact worth reading before opening it. */
    detail?: ReactNode;
    /** Drawn before the title, such as Temari beside her own line. */
    mark?: ReactNode;
    /** The title is Temari speaking, so it takes her face. */
    voice?: boolean;
    /** `horizon` paints the row lime, for something earned. */
    tone?: 'default' | 'horizon';
    /**
     * Keep the closed body on the page, so find-in-page and `revealAnchor` can
     * open it. Off, the body mounts on the first tap and stays mounted.
     */
    findable?: boolean;
    /** Open on arrival, for a visitor sent here to read the body. */
    defaultOpen?: boolean;
    children: ReactNode;
}

/** A soft card that is one row until tapped: a title, one fact, and the rest behind the chevron. */
export default function FoldCard({
    title,
    detail,
    mark,
    voice = false,
    tone = 'default',
    findable = false,
    defaultOpen = false,
    children,
}: Readonly<FoldCardProps>) {
    const earned = tone === 'horizon';
    const [opened, setOpened] = useState(defaultOpen);

    return (
        <Card padding="none">
            <Collapsible
                defaultOpen={defaultOpen}
                onOpenChange={(open) => open && setOpened(true)}
            >
                <h2>
                    <CollapsibleTrigger
                        className={cn(
                            'group pad-card pressable focus-ring flex w-full items-center gap-3 rounded-panel text-left transition-colors',
                            earned ? 'bg-horizon text-sky' : 'hover:bg-muted',
                        )}
                    >
                        {mark}
                        <span className="min-w-0 flex-1">
                            <span
                                className={cn(
                                    'block text-balance',
                                    voice ? 'type-voice' : 'type-title',
                                )}
                            >
                                {title}
                            </span>{' '}
                            {detail && (
                                <span
                                    className={cn(
                                        'type-label mt-0.5 block',
                                        !earned && 'text-text-2',
                                    )}
                                >
                                    {detail}
                                </span>
                            )}
                        </span>
                        <Icon
                            icon={ChevronDown}
                            width={20}
                            height={20}
                            aria-hidden
                            className="flex-none transition-transform group-data-[panel-open]:rotate-180 motion-reduce:transition-none"
                        />
                    </CollapsibleTrigger>
                </h2>
                <CollapsibleContent
                    keepMounted={opened}
                    hiddenUntilFound={findable}
                >
                    <div
                        className={cn(
                            'px-(--pad-card) pb-(--pad-card)',
                            earned && 'pt-(--pad-card)',
                        )}
                    >
                        {children}
                    </div>
                </CollapsibleContent>
            </Collapsible>
        </Card>
    );
}
