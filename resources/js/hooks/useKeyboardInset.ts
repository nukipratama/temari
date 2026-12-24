import { useSyncExternalStore } from 'react';

function subscribe(onChange: () => void): () => void {
    const view = window.visualViewport;
    view?.addEventListener('resize', onChange);
    view?.addEventListener('scroll', onChange);

    return () => {
        view?.removeEventListener('resize', onChange);
        view?.removeEventListener('scroll', onChange);
    };
}

function measure(): number {
    const view = window.visualViewport;
    // A pinch zoom shrinks the visual viewport too, with no keyboard up.
    if (!view || view.scale !== 1) {
        return 0;
    }

    return Math.max(
        0,
        Math.round(window.innerHeight - view.height - view.offsetTop),
    );
}

/** How much of the page's bottom the on-screen keyboard covers, for anything fixed there. */
export function useKeyboardInset(): number {
    return useSyncExternalStore(subscribe, measure, () => 0);
}
