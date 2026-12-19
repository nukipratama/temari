import type { ComponentProps, ComponentType, ReactNode } from 'react';

import { createElement, useEffect, useEffectEvent, useState } from 'react';

import { showToast } from '@/hooks/useToast';
import {
    diagnoseFailedDownload,
    type DownloadFailure,
} from '@/lib/downloadFailure';
import { reloadDocument } from '@/lib/reloadDocument';

// React's own `lazy` is typed this way; narrowing it stops props inferring.
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type AnyComponent = ComponentType<any>;

type Load<T> = () => Promise<{ default: T }>;

type Download<T> = { piece: T } | { failure: DownloadFailure };

/** One module's download, shared by everything that renders it. A failure is never remembered, so the next call asks again. */
function createDownload<T extends AnyComponent>(load: Load<T>) {
    let loaded: { piece: T } | null = null;
    let inFlight: Promise<Download<T>> | null = null;
    let failures = 0;

    const attempt = async (): Promise<Download<T>> => {
        try {
            const module = await load();
            failures = 0;
            loaded = { piece: module.default };

            return loaded;
        } catch {
            failures += 1;

            return { failure: await diagnoseFailedDownload(failures) };
        } finally {
            inFlight = null;
        }
    };

    return {
        loaded: () => loaded,
        start: (): Promise<Download<T>> =>
            loaded ? Promise.resolve(loaded) : (inFlight ??= attempt()),
        preload: (): void => {
            load().then(
                (module) => {
                    loaded = { piece: module.default };
                },
                () => {},
            );
        },
    };
}

/** Returns a function that takes the message down. */
function explain(failure: DownloadFailure): () => void {
    if (failure === 'retry') {
        return showToast(
            "couldn't open that. check your connection, then tap it again.",
        );
    }

    return showToast(
        failure === 'updated'
            ? 'temari just updated. reload to open that.'
            : "couldn't open that. try a reload.",
        { label: 'reload', onPress: reloadDocument },
    );
}

interface IslandProps {
    /** Holds the space the piece will take while it downloads. */
    fallback?: ReactNode;
    /** Stands in for the piece when it can't download; leave it out only where the page reads complete without it. */
    missing?: (state: {
        failure: DownloadFailure;
        onRetry: () => void;
    }) => ReactNode;
}

/** A piece that is part of the page: a chart, a map, a control. */
export function lazyIsland<T extends AnyComponent>(load: Load<T>) {
    const download = createDownload(load);

    function Island(islandProps: ComponentProps<T> & IslandProps) {
        const {
            fallback = null,
            missing = () => null,
            ...props
        } = islandProps as IslandProps & Record<string, unknown>;
        const [result, setResult] = useState<Download<T> | null>(
            download.loaded,
        );

        useEffect(() => {
            if (result !== null) return;
            let current = true;
            void download.start().then((next) => {
                if (current) setResult(next);
            });

            return () => {
                current = false;
            };
        }, [result]);

        if (result === null) return fallback;
        if ('failure' in result) {
            return missing({
                failure: result.failure,
                onRetry: () => setResult(null),
            });
        }

        return createElement(result.piece, props as ComponentProps<T>);
    }

    Island.preload = download.preload;

    return Island;
}

interface TapIslandProps {
    asked: boolean;
    onDownloadFailed: () => void;
}

/**
 * A piece a tap opens: a sheet, a dialog, a form. It downloads the first time
 * it is `asked` for. When that fails the runner is told, and
 * `onDownloadFailed` puts the control back so another tap asks again.
 */
export function tapIsland<T extends AnyComponent>(load: Load<T>) {
    const download = createDownload(load);
    let clearMessage = (): void => undefined;

    return function TapIsland(tapProps: ComponentProps<T> & TapIslandProps) {
        const { asked, onDownloadFailed, ...props } =
            tapProps as unknown as TapIslandProps & Record<string, unknown>;
        const [ready, setReady] = useState<{ piece: T } | null>(null);
        const wanted = asked && ready === null;

        const settle = useEffectEvent((result: Download<T>) => {
            if ('piece' in result) {
                clearMessage();
                setReady(result);

                return;
            }
            clearMessage = explain(result.failure);
            onDownloadFailed();
        });

        useEffect(() => {
            if (!wanted) return;
            let current = true;
            void download.start().then((result) => {
                if (current) settle(result);
            });

            return () => {
                current = false;
            };
        }, [wanted]);

        return ready === null
            ? null
            : createElement(ready.piece, props as ComponentProps<T>);
    };
}
