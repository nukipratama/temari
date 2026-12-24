import { createPortal } from 'react-dom';

import type { SaveState } from '@/pages/Settings/useSettingsDraft';

import PillButton from '@/components/ui/PillButton';
import { useKeyboardInset } from '@/hooks/useKeyboardInset';
import { cn } from '@/lib/cn';

interface SaveBarProps {
    count: number;
    /** What stops the save, or null when it can go ahead. */
    problem: string | null;
    rebuildsPlan: boolean;
    state: SaveState;
    onUndo: () => void;
    onSave: () => void;
}

const SAVED_DETAIL = {
    rebuilt: 'your plan is rebuilt',
    rebuilding: 'your plan is being rebuilt',
} as const;

function wording({
    count,
    problem,
    rebuildsPlan,
    state,
}: Pick<SaveBarProps, 'count' | 'problem' | 'rebuildsPlan' | 'state'>): {
    title: string;
    detail: string | null;
} {
    if (state.phase === 'saving') {
        return {
            title: 'saving…',
            detail: state.plan ? 'rebuilding your plan' : null,
        };
    }
    if (count === 0 && state.phase === 'saved') {
        return {
            title: 'saved',
            detail: state.plan && SAVED_DETAIL[state.plan],
        };
    }
    if (state.phase === 'failed') {
        return {
            title: "didn't save",
            detail:
                count === 1
                    ? 'your change is still here'
                    : `your ${count} changes are still here`,
        };
    }

    return {
        title: count === 1 ? '1 change' : `${count} changes`,
        detail: problem ?? (rebuildsPlan ? 'rebuilds your plan' : null),
    };
}

/** The one way settings save: fixed above the page's end while anything is unsaved, saving or just saved. */
export default function SaveBar({
    count,
    problem,
    rebuildsPlan,
    state,
    onUndo,
    onSave,
}: Readonly<SaveBarProps>) {
    const keyboard = useKeyboardInset();
    const saving = state.phase === 'saving';
    const saved = count === 0 && state.phase === 'saved';
    const failed = state.phase === 'failed';
    if (count === 0 && !saving && !saved) {
        return null;
    }

    const { title, detail } = wording({ count, problem, rebuildsPlan, state });
    const blocked = problem !== null && !saving;

    return createPortal(
        <section
            aria-label="unsaved changes"
            data-save-bar
            style={keyboard > 0 ? { bottom: keyboard } : undefined}
            className="fixed inset-x-0 bottom-0 z-30 border-t border-border bg-popover pt-3 pr-[max(1rem,env(safe-area-inset-right))] pb-[max(0.75rem,env(safe-area-inset-bottom))] pl-[max(1rem,env(safe-area-inset-left))] text-popover-foreground shadow-e2"
        >
            <div className="mx-auto flex min-h-11 w-full items-center gap-2 min-[900px]:max-w-column min-[900px]:px-6 min-[1280px]:max-w-column-wide">
                <div
                    role={failed ? 'alert' : 'status'}
                    className="min-w-0 flex-1"
                >
                    <p
                        className={cn(
                            'type-body font-bold',
                            saved && 'text-leaf-ink',
                            failed && 'text-ember-ink',
                        )}
                    >
                        {title}
                    </p>
                    {detail !== null && (
                        <p
                            className={cn(
                                'type-label',
                                blocked && !failed
                                    ? 'text-ember-ink'
                                    : 'text-text-2',
                            )}
                        >
                            {detail}
                        </p>
                    )}
                </div>
                {!saving && !saved && (
                    <PillButton
                        tone="ghost"
                        className="min-h-11 flex-none"
                        onClick={onUndo}
                    >
                        undo
                    </PillButton>
                )}
                {!saved && (
                    <PillButton
                        tone="horizon"
                        className="min-h-11 flex-none"
                        disabled={saving || blocked}
                        onClick={onSave}
                    >
                        {failed ? 'try again' : 'save'}
                    </PillButton>
                )}
            </div>
        </section>,
        document.body,
    );
}
