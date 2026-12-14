import { useCallback, useEffect, useRef, useState } from 'react';

import type { Print } from '@/lib/card/print';
import type {
    CardAspect,
    CardFactsPayload,
    CardOptions,
    CardStyle,
    PrintKind,
    StickerInk,
    StickerStyle,
} from '@/lib/card/types';

import { printKey, printTargets, renderPrint } from '@/lib/card/print';

export interface PrintState {
    /** The print for the current tuple, once it has been drawn. */
    print: Print | null;
    /** The last print this style drew, kept so a switch dims rather than blanks. */
    previous: Print | null;
    failed: boolean;
}

/** The last thing each style produced, and which tuple it was for. */
type Result = { key: string; print: Print | null };

type PrintStyle = CardStyle | StickerStyle;

type States = Partial<Record<PrintStyle, PrintState>>;

/** Four tuples of three styles: the one on screen plus the last few toggles a user flips back through. */
const MAX_MEMO = 12;

/** Revokes the oldest prints beyond the bound, sparing the pinned keys, and returns the evicted keys. */
function evictOldest(
    memo: Map<string, Print>,
    pinned: ReadonlySet<string>,
): string[] {
    const evicted: string[] = [];
    for (const [key, print] of memo) {
        if (memo.size - evicted.length <= MAX_MEMO) break;
        if (pinned.has(key)) continue;
        URL.revokeObjectURL(print.url);
        evicted.push(key);
    }
    for (const key of evicted) memo.delete(key);

    return evicted;
}

/**
 * Draws every print of the current kind for the current aspect or ink and fact
 * toggles, current style first so the hero lands before its neighbours, and
 * memoises every result by `{kind, style, aspect or ink, facts}` — switching
 * back to a tuple already drawn is a map lookup, not a redraw. The memo is
 * bounded to {@link MAX_MEMO} prints; the oldest beyond it are revoked, never
 * the tuple on screen or a style's last print.
 */
export function useCardPrints(
    facts: CardFactsPayload | null,
    options: CardOptions,
    kind: PrintKind,
    style: PrintStyle,
    aspect: CardAspect,
    ink: StickerInk,
): { states: States; retry: () => void } {
    const [results, setResults] = useState<Partial<Record<PrintStyle, Result>>>(
        {},
    );
    const [prints, setPrints] = useState<Record<string, Print>>({});
    const [attempt, setAttempt] = useState(0);
    const memoRef = useRef(new Map<string, Print>());
    const openRef = useRef(true);
    const currentRef = useRef(new Set<string>());
    const lastDrawnRef = useRef<Partial<Record<PrintStyle, string>>>({});

    useEffect(() => {
        const cache = memoRef.current;
        openRef.current = true;

        return () => {
            openRef.current = false;
            for (const print of cache.values()) URL.revokeObjectURL(print.url);
            cache.clear();
        };
    }, []);

    useEffect(() => {
        if (facts === null) return;

        let live = true;
        const targets = printTargets(facts, kind, aspect, ink);
        currentRef.current = new Set(
            targets.map((target) => printKey(target, options)),
        );
        // The style on screen is drawn first; the thumbnails can arrive a beat
        // later without anyone noticing.
        const order = [
            ...targets.filter((target) => target.style === style),
            ...targets.filter((target) => target.style !== style),
        ];

        void (async () => {
            for (const target of order) {
                const each = target.style;
                const key = printKey(target, options);
                const memoised = memoRef.current.get(key);
                if (memoised !== undefined) {
                    memoRef.current.delete(key);
                    memoRef.current.set(key, memoised);
                    continue;
                }

                let print: Print | null = null;
                try {
                    print = await renderPrint(facts, options, target);
                } catch {
                    print = null;
                }
                if (print !== null) {
                    // A finished print is worth keeping even when its pass was
                    // superseded: the key fully describes it, so switching back
                    // is a lookup rather than the same draw again.
                    if (!openRef.current) {
                        URL.revokeObjectURL(print.url);
                        return;
                    }
                    memoRef.current.set(key, print);
                    const evicted = evictOldest(
                        memoRef.current,
                        new Set([
                            ...currentRef.current,
                            ...Object.values(lastDrawnRef.current),
                        ]),
                    );
                    const kept = print;
                    setPrints((prev) => {
                        const next = { ...prev, [key]: kept };
                        for (const gone of evicted) delete next[gone];

                        return next;
                    });
                }
                if (!live) return;
                lastDrawnRef.current[each] = key;
                setResults((prev) => ({ ...prev, [each]: { key, print } }));
            }
        })();

        return () => {
            live = false;
        };
    }, [facts, options, kind, aspect, ink, style, attempt]);

    const retry = useCallback(() => setAttempt((n) => n + 1), []);

    const states: States = {};
    for (const target of facts === null
        ? []
        : printTargets(facts, kind, aspect, ink)) {
        const each = target.style;
        const key = printKey(target, options);
        const result = results[each];
        states[each] = {
            print: prints[key] ?? null,
            previous: result?.print ?? null,
            failed: result?.key === key && result.print === null,
        };
    }

    return { states, retry };
}
