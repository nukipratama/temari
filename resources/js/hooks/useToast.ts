import { useSyncExternalStore } from 'react';

export interface ToastAction {
    label: string;
    onPress: () => void;
}

export interface Toast {
    id: number;
    message: string;
    action?: ToastAction;
}

export const TOAST_DISMISS_MS = 4000;
/** Longer, so there is time to read the message and reach the button. */
export const ACTION_TOAST_DISMISS_MS = 10_000;

let current: Toast | null = null;
let nextId = 0;
let dismissTimer: ReturnType<typeof setTimeout> | undefined;
const listeners = new Set<() => void>();

function publish(toast: Toast | null): void {
    current = toast;
    listeners.forEach((listener) => listener());
}

/**
 * Shows `message` in the shell's toast, replacing any toast still on screen.
 * Returns a function that takes this toast down early.
 */
export function showToast(message: string, action?: ToastAction): () => void {
    clearTimeout(dismissTimer);
    nextId += 1;
    const id = nextId;
    publish({ id, message, action });
    dismissTimer = setTimeout(
        () => publish(null),
        action ? ACTION_TOAST_DISMISS_MS : TOAST_DISMISS_MS,
    );

    return () => {
        if (current?.id !== id) return;
        clearTimeout(dismissTimer);
        publish(null);
    };
}

function subscribe(onChange: () => void): () => void {
    listeners.add(onChange);
    return () => listeners.delete(onChange);
}

export function useToast(): Toast | null {
    return useSyncExternalStore(
        subscribe,
        () => current,
        () => null,
    );
}
