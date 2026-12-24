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

/**
 * The one way settings save: a glass pill above the page's end while anything is unsaved, saving or just saved.
 * It turns solid while something is wrong, because the colour that says so cannot stay readable on glass.
 */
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
    const wrong = failed || blocked;

    return createPortal(
        <section
            aria-label="unsaved changes"
            data-save-bar
            style={keyboard > 0 ? { bottom: keyboard + 8 } : undefined}
            className="pointer-events-none fixed inset-x-0 bottom-[max(0.875rem,calc(env(safe-area-inset-bottom)+0.25rem))] z-30 pr-[max(0.875rem,env(safe-area-inset-right))] pl-[max(0.875rem,env(safe-area-inset-left))]"
        >
            <div
                className={cn(
                    'pointer-events-auto mx-auto flex min-h-15 w-full items-center gap-2 rounded-4xl py-2 pr-2 pl-5 text-foreground min-[900px]:max-w-column min-[1280px]:max-w-column-wide',
                    wrong
                        ? 'bg-popover shadow-e2 forced-colors:outline'
                        : 'glass',
                )}
            >
                <div
                    role={failed ? 'alert' : 'status'}
                    className="min-w-0 flex-1"
                >
                    <p
                        className={cn(
                            'type-body font-bold',
                            failed && 'text-ember-ink',
                        )}
                    >
                        {title}
                    </p>
                    {detail !== null && (
                        <p
                            className={cn(
                                'type-label',
                                blocked && !failed && 'text-ember-ink',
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
