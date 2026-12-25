import type { ReactNode } from 'react';

import { ChevronDown } from 'lucide-react';
import { useState } from 'react';

import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Icon, type IconComponent } from '@/components/ui/Icon';

/** One settings group: a row stating what is saved now, opened in place by a tap. */
export default function SettingsGroupRow({
    icon,
    title,
    detail,
    unsaved = false,
    defaultOpen = false,
    children,
}: Readonly<{
    icon: IconComponent;
    title: string;
    detail: string;
    /** Says the group holds a change the save bar has not saved. */
    unsaved?: boolean;
    defaultOpen?: boolean;
    children: ReactNode;
}>) {
    const [opened, setOpened] = useState(defaultOpen);

    return (
        <Collapsible
            className="-mx-2"
            defaultOpen={defaultOpen}
            onOpenChange={(open) => open && setOpened(true)}
        >
            <h3>
                <CollapsibleTrigger className="group pressable focus-ring flex min-h-15 w-full items-center gap-3 rounded-md px-2 py-2.5 text-left transition-colors hover:bg-muted">
                    <span className="flex size-9 flex-none items-center justify-center rounded-full bg-secondary text-foreground transition-colors group-data-[panel-open]:bg-icon-accent group-data-[panel-open]:text-btn-primary-fg">
                        <Icon icon={icon} width={18} height={18} aria-hidden />
                    </span>
                    <span className="min-w-0 flex-1">
                        <span className="type-body block font-bold">
                            {title}
                        </span>{' '}
                        <span className="type-label block text-text-2">
                            {detail}
                        </span>{' '}
                        {unsaved && (
                            <span className="type-label block text-horizon-ink">
                                not saved yet
                            </span>
                        )}
                    </span>
                    <Icon
                        icon={ChevronDown}
                        width={18}
                        height={18}
                        aria-hidden
                        className="flex-none text-text-3 transition-transform group-data-[panel-open]:rotate-180 motion-reduce:transition-none"
                    />
                </CollapsibleTrigger>
            </h3>
            <CollapsibleContent keepMounted={opened}>
                <div className="px-2 pt-3 pb-5">{children}</div>
            </CollapsibleContent>
        </Collapsible>
    );
}
