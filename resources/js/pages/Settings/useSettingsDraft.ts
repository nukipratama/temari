import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import { useDemoGuard } from '@/hooks/useDemoGuard';
import { useTheme } from '@/hooks/useTheme';
import { hapticCommit } from '@/lib/haptics';
import {
    changesByGroup,
    PLAN_GROUPS,
    saveProblem,
    saveRequest,
    type SettingsEdits,
    type SettingsGroup,
    type SettingsValues,
} from '@/lib/settingsDraft';

export const SAVED_NOTICE_MS = 2500;

type ServerGroup = Exclude<SettingsGroup, 'theme'>;

export type SaveState =
    | { phase: 'editing' | 'failed' }
    | { phase: 'saving'; plan: boolean }
    | { phase: 'saved'; plan: 'rebuilt' | 'rebuilding' | null };

const SERVER_GROUPS: readonly ServerGroup[] = [
    'notifications',
    'zones',
    'training',
];

function without(edits: SettingsEdits, group: SettingsGroup): SettingsEdits {
    const rest = { ...edits };
    delete rest[group];

    return rest;
}

/**
 * Every setting's unsaved changes, held above the rows so closing one keeps
 * them. `save` sends each changed group to its own endpoint in turn and stops
 * at the first refusal, so only what did not save is left as a change.
 */
export function useSettingsDraft(saved: Omit<SettingsValues, 'theme'>) {
    const { preference, setTheme } = useTheme();
    const [edits, setEdits] = useState<SettingsEdits>({});
    const [state, setState] = useState<SaveState>({ phase: 'editing' });
    const demo = useDemoGuard();
    const noticeTimerRef = useRef<number | undefined>(undefined);

    useEffect(() => () => window.clearTimeout(noticeTimerRef.current), []);

    const savedValues: SettingsValues = { ...saved, theme: preference };
    const values: SettingsValues = { ...savedValues, ...edits };
    const changes = changesByGroup(savedValues, values);
    const count = Object.values(changes).reduce((sum, n) => sum + n, 0);
    const problem = saveProblem(values, changes);

    const discard = (group: SettingsGroup) =>
        setEdits((current) => without(current, group));

    /** Drops a group that saved, unless it was edited again while the request was out. */
    const settle = (group: SettingsGroup) =>
        setEdits((current) =>
            current[group] === edits[group] ? without(current, group) : current,
        );

    const finish = (sent: ServerGroup[], planQueued: boolean) => {
        const plan = !sent.some((group) => PLAN_GROUPS.includes(group))
            ? null
            : planQueued || sent.includes('zones')
              ? 'rebuilding'
              : 'rebuilt';
        hapticCommit();
        setState({ phase: 'saved', plan });
        noticeTimerRef.current = window.setTimeout(
            () => setState({ phase: 'editing' }),
            SAVED_NOTICE_MS,
        );
    };

    const send = (sent: ServerGroup[], index: number, planQueued: boolean) => {
        const group = sent[index];
        if (group === undefined) {
            finish(sent, planQueued);

            return;
        }

        const { url, data } = saveRequest(group, values);
        let accepted = false;
        let queued = planQueued;
        router.patch(url, data, {
            preserveScroll: true,
            onSuccess: (page) => {
                accepted = true;
                const { flash } = page.props as {
                    flash?: { info?: string | null };
                };
                queued ||= Boolean(flash?.info);
                settle(group);
            },
            onHttpException: () => false,
            onFinish: () => {
                if (accepted) {
                    send(sent, index + 1, queued);
                } else {
                    setState({ phase: 'failed' });
                }
            },
        });
    };

    const save = () => {
        if (count === 0 || problem !== null || state.phase === 'saving') {
            return;
        }

        window.clearTimeout(noticeTimerRef.current);
        if (changes.theme > 0) {
            setTheme(values.theme);
            settle('theme');
        }

        const sent = SERVER_GROUPS.filter((group) => changes[group] > 0);
        if (sent.length === 0) {
            finish(sent, false);

            return;
        }

        demo.guard(() => {
            setState({
                phase: 'saving',
                plan: sent.some((group) => PLAN_GROUPS.includes(group)),
            });
            send(sent, 0, false);
        });
    };

    return {
        savedTheme: preference,
        values,
        changes,
        count,
        problem,
        state,
        rebuildsPlan: PLAN_GROUPS.some((group) => changes[group] > 0),
        change: <G extends SettingsGroup>(
            group: G,
            value: SettingsValues[G],
        ) => {
            window.clearTimeout(noticeTimerRef.current);
            setEdits((current) => ({ ...current, [group]: value }));
            setState((current) =>
                current.phase === 'saving' ? current : { phase: 'editing' },
            );
        },
        discard,
        undo: () => {
            setEdits({});
            setState({ phase: 'editing' });
        },
        save,
        demoOpen: demo.open,
        setDemoOpen: demo.setOpen,
    };
}

export type SettingsDraft = ReturnType<typeof useSettingsDraft>;
