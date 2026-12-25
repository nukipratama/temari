import { ChartColumn, Copy, Download, Share, X } from 'lucide-react';
import { useEffect, useState } from 'react';

import {
    useCardPrints,
    type PrintState,
} from '@/components/card/useCardPrints';
import { Icon, type IconComponent } from '@/components/ui/Icon';
import Overlay from '@/components/ui/Overlay';
import PillButton from '@/components/ui/PillButton';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useHorizontalSwipe } from '@/hooks/useHorizontalSwipe';
import { hasFact } from '@/lib/card/facts';
import { STICKER_INK_HEX } from '@/lib/card/palette';
import { printsFact, printTargets, type Print } from '@/lib/card/print';
import {
    ALL_FACTS,
    PRINT_KINDS,
    STICKER_INKS,
    type CardFactsPayload,
    type CardOptions,
    type CardStyle,
    type PrintKind,
    type PrintTarget,
    type StickerInk,
    type StickerStyle,
} from '@/lib/card/types';
import { cn } from '@/lib/cn';
import { iconButtonVariants } from '@/lib/variants';

/** What the page hands the modal: the run, its facts, and the share copy. */
export interface ShareCardTarget {
    name: string;
    /** Everything a print draws, resolved server-side with the run page. */
    facts: CardFactsPayload | null;
    /** Run detail page URL, the fallback when native file sharing isn't available. */
    shareUrl: string;
    /** Temari's share caption. It goes along with a shared link; temari's line sticker prints it. */
    quote: string | null;
}

const STYLE_LABELS: Record<CardStyle | StickerStyle, string> = {
    run: 'run',
    pass: 'pass',
    map: 'map',
    splits: 'splits',
    ring: 'ring',
    stats: 'three numbers',
    figure: 'big number',
    trace: 'route + place',
    line: "temari's line",
    splitbars: 'splits',
};

/** The see-through checkerboard behind a sticker, dark under white ink and light under black. */
const CHECKER: Record<StickerInk, React.CSSProperties> = {
    white: checker('var(--color-sky)', 'var(--color-sky-2)'),
    black: checker('var(--color-cream)', 'var(--color-cream-deep)'),
};

function checker(base: string, square: string): React.CSSProperties {
    return {
        backgroundColor: base,
        backgroundImage: `conic-gradient(${square} 25%, transparent 0 50%, ${square} 0 75%, transparent 0)`,
        backgroundSize: '16px 16px',
    };
}

const FACT_CHIPS: Array<{ key: keyof CardOptions; label: string }> = [
    { key: 'hr', label: 'heart rate' },
    { key: 'elevation', label: 'climb' },
    { key: 'weather', label: 'weather' },
];

/** The shared toggle group as one full-width segmented bar. */
const SEGMENTS_CLASS = 'flex-nowrap gap-1 rounded-full bg-muted p-1';
const SEGMENT_CLASS =
    'flex-1 border-transparent text-sm font-bold text-muted-foreground hover:border-transparent data-[pressed]:border-transparent data-[pressed]:bg-card data-[pressed]:text-foreground data-[pressed]:shadow-e1';

/**
 * The share popup: a bottom sheet at phone width, a centred dialog on a
 * desktop. A card/sticker switch, one large preview with a thumbnail picker
 * under it, the sticker ink or the optional-fact chips, and an action bar
 * pinned at the foot with share as its lead.
 *
 * Everything is drawn in the browser, so a switch is a local redraw and only a
 * genuinely new tuple shows any progress.
 */
export default function ShareCardModal({
    open,
    card,
    onClose,
}: Readonly<{
    open: boolean;
    card: ShareCardTarget | null;
    onClose: () => void;
}>) {
    const [kind, setKind] = useState<PrintKind>('card');
    const [cardStyle, setCardStyle] = useState<CardStyle>('run');
    const [stickerStyle, setStickerStyle] = useState<StickerStyle>('ring');
    const [ink, setInk] = useState<StickerInk>('white');
    const [facts, setFacts] = useState<CardOptions>(ALL_FACTS);
    const [status, setStatus] = useState<{
        tone: 'ok' | 'err';
        text: string;
    } | null>(null);

    const sticker = kind === 'sticker';
    const payload = card?.facts ?? null;
    const splitsOff = payload?.splits_unavailable ?? null;
    const targets = payload === null ? [] : printTargets(payload, kind, ink);
    const styles = targets.map((each) => each.style);
    const picked = sticker ? stickerStyle : cardStyle;
    const fallback = sticker ? 'ring' : 'run';
    const style = styles.includes(picked) ? picked : fallback;
    const target = targets.find((each) => each.style === style);
    const chips =
        payload === null || target === undefined
            ? []
            : FACT_CHIPS.filter(
                  ({ key }) => hasFact(payload, key) && printsFact(target, key),
              );

    const { states, retry } = useCardPrints(payload, facts, kind, style, ink);

    // Auto-clear the status line so it reads as a transient toast.
    useEffect(() => {
        if (status === null) return;
        const id = globalThis.setTimeout(() => setStatus(null), 2600);
        return () => globalThis.clearTimeout(id);
    }, [status]);

    const pick = (next: PrintTarget) => {
        if (next.kind === 'sticker') {
            setStickerStyle(next.style);
        } else {
            setCardStyle(next.style);
        }
    };

    const step = (delta: number) => {
        const next = targets[styles.indexOf(style) + delta];
        if (next !== undefined) pick(next);
    };

    const touchHandlers = useHorizontalSwipe((direction) =>
        step(direction === 'left' ? 1 : -1),
    );

    if (card === null) return null;

    const current = states[style] ?? EMPTY_STATE;
    const print = current.print;

    const fileName = `${card.name.replace(/[^\w-]+/g, '-').toLowerCase()}-${sticker ? `${style}-${ink}` : style}.png`;

    const handleShare = async () => {
        const file =
            print === null
                ? null
                : new File([print.blob], fileName, { type: 'image/png' });

        if (typeof navigator.share === 'function') {
            if (file !== null && navigator.canShare?.({ files: [file] })) {
                try {
                    await navigator.share({
                        files: [file],
                        title: `${card.name} · Temari`,
                    });
                } catch (error) {
                    const closedOrAlreadyOpen =
                        error instanceof DOMException &&
                        ['AbortError', 'InvalidStateError'].includes(
                            error.name,
                        );
                    if (!closedOrAlreadyOpen) {
                        setStatus({
                            tone: 'err',
                            text: "couldn't share the print. try download instead.",
                        });
                    }
                }
                return;
            }
            try {
                await navigator.share({
                    title: `${card.name} · Temari`,
                    text: card.quote ?? undefined,
                    url: card.shareUrl,
                });
            } catch {
                // user cancelled or the sheet is unavailable
            }
            return;
        }

        if (navigator.clipboard?.writeText !== undefined) {
            try {
                await navigator.clipboard.writeText(card.shareUrl);
                setStatus({ tone: 'ok', text: 'run link copied.' });
            } catch {
                setStatus({ tone: 'err', text: "couldn't copy the link." });
            }
            return;
        }

        setStatus({ tone: 'err', text: "this browser can't share." });
    };

    const handleCopy = async () => {
        if (
            print === null ||
            typeof ClipboardItem === 'undefined' ||
            navigator.clipboard?.write === undefined
        ) {
            setStatus({
                tone: 'err',
                text: "this browser can't copy images. use share instead.",
            });
            return;
        }
        try {
            await navigator.clipboard.write([
                new ClipboardItem({ 'image/png': print.blob }),
            ]);
            setStatus({
                tone: 'ok',
                text: sticker ? 'sticker copied.' : 'print copied.',
            });
        } catch {
            setStatus({
                tone: 'err',
                text: "couldn't copy the print. try share instead.",
            });
        }
    };

    const handleDownload = () => {
        if (print === null) return;
        const link = document.createElement('a');
        link.href = print.url;
        link.download = fileName;
        link.click();
    };

    const ready = print !== null;

    return (
        <Overlay
            open={open}
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
            backdropProps={{
                className: 'backdrop-reveal fixed inset-0 z-[50]',
                style: {
                    background: 'var(--scrim)',
                    backdropFilter: 'blur(6px)',
                },
            }}
            aria-label="share this run"
            className={cn(
                'panel-reveal fixed inset-x-0 bottom-0 z-[51] flex max-h-[96dvh] flex-col gap-3.5 overflow-y-auto rounded-t-panel bg-card px-5 pt-3.5 text-card-foreground shadow-e4',
                'min-[900px]:inset-x-auto min-[900px]:bottom-auto min-[900px]:left-1/2 min-[900px]:top-1/2 min-[900px]:w-[480px] min-[900px]:max-h-[94dvh] min-[900px]:-translate-x-1/2 min-[900px]:-translate-y-1/2 min-[900px]:rounded-panel',
                '[--print-h:min(375px,46dvh)] min-[900px]:[--print-h:clamp(16rem,94dvh-23rem,486px)]',
            )}
        >
            <div className="grid grid-cols-[2.75rem_minmax(0,1fr)_2.75rem] items-center">
                <h2 className="type-title col-start-2 text-center">share</h2>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="close"
                    className={iconButtonVariants()}
                >
                    <Icon icon={X} width={20} aria-hidden />
                </button>
            </div>

            <ToggleGroup
                value={kind}
                onValueChange={setKind}
                size="md"
                aria-label="print kind"
                className={SEGMENTS_CLASS}
            >
                {PRINT_KINDS.map((option) => (
                    <ToggleGroupItem
                        key={option}
                        value={option}
                        className={SEGMENT_CLASS}
                    >
                        {option}
                    </ToggleGroupItem>
                ))}
            </ToggleGroup>

            <div
                role="toolbar"
                aria-label="print style"
                tabIndex={0}
                onKeyDown={(event) => {
                    if (event.key === 'ArrowLeft') step(-1);
                    if (event.key === 'ArrowRight') step(1);
                }}
                {...touchHandlers}
                className={cn(
                    'focus-ring flex flex-none touch-pan-y items-center justify-center rounded-panel',
                    sticker
                        ? 'h-[calc(var(--print-h)*0.85)] p-5'
                        : 'h-[var(--print-h)]',
                )}
                style={sticker ? CHECKER[ink] : undefined}
            >
                {sticker ? (
                    <StickerPreview
                        label={STYLE_LABELS[style]}
                        state={current}
                        onRetry={retry}
                    />
                ) : (
                    <PrintSlot
                        label={STYLE_LABELS[style]}
                        state={current}
                        onRetry={retry}
                    />
                )}
            </div>

            <div
                role="group"
                aria-label="style"
                className="flex flex-wrap justify-center gap-2.5"
            >
                {targets.map((each) => (
                    <Thumbnail
                        key={each.style}
                        label={STYLE_LABELS[each.style]}
                        state={states[each.style] ?? EMPTY_STATE}
                        selected={each.style === style}
                        checker={sticker ? CHECKER[ink] : undefined}
                        onSelect={() => pick(each)}
                    />
                ))}
                {splitsOff !== null && (
                    <UnavailableThumbnail
                        label={STYLE_LABELS.splits}
                        reason={splitsOff}
                    />
                )}
            </div>
            {splitsOff !== null && (
                <p className="type-label flex items-center justify-center gap-1.5 text-text-3">
                    <Icon icon={ChartColumn} width={13} aria-hidden />
                    splits are off: {splitsOff}
                </p>
            )}

            {sticker && (
                <ToggleGroup
                    value={ink}
                    onValueChange={setInk}
                    size="md"
                    aria-label="ink"
                    className={SEGMENTS_CLASS}
                >
                    {STICKER_INKS.map((option) => (
                        <ToggleGroupItem
                            key={option}
                            value={option}
                            className={SEGMENT_CLASS}
                        >
                            <span
                                aria-hidden
                                className="size-3.5 rounded-full border border-border-strong"
                                style={{
                                    backgroundColor: STICKER_INK_HEX[option],
                                }}
                            />
                            {option} ink
                        </ToggleGroupItem>
                    ))}
                </ToggleGroup>
            )}

            {chips.length > 0 && (
                <div className="flex flex-wrap justify-center gap-2">
                    {chips.map(({ key, label }) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() =>
                                setFacts((prev) => ({
                                    ...prev,
                                    [key]: !prev[key],
                                }))
                            }
                            aria-pressed={facts[key]}
                            className={cn(
                                'focus-ring pressable type-label min-h-11 rounded-full border px-4 font-bold transition',
                                facts[key]
                                    ? 'border-transparent bg-secondary text-foreground'
                                    : 'border-border text-text-3',
                            )}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            )}

            <div className="sticky bottom-0 -mx-5 mt-auto bg-card px-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] pt-1">
                <div className="flex items-center gap-2.5">
                    <PillButton
                        tone="horizon"
                        onClick={() => void handleShare()}
                        disabled={!ready}
                        className="type-body min-h-13 flex-1 justify-center font-extrabold"
                    >
                        <Icon icon={Share} width={20} aria-hidden />
                        share
                    </PillButton>
                    <IconAction
                        icon={Copy}
                        label="copy image"
                        disabled={!ready}
                        onClick={() => void handleCopy()}
                    />
                    <IconAction
                        icon={Download}
                        label="download"
                        disabled={!ready}
                        onClick={handleDownload}
                    />
                </div>

                {status !== null && (
                    <p
                        role="status"
                        aria-live="polite"
                        className={cn(
                            'type-label mt-2.5 text-center',
                            status.tone === 'ok'
                                ? 'text-leaf-ink'
                                : 'text-ember-ink',
                        )}
                    >
                        {status.text}
                    </p>
                )}
            </div>
        </Overlay>
    );
}

const EMPTY_STATE: PrintState = { print: null, previous: null, failed: false };

function IconAction({
    icon,
    label,
    disabled,
    onClick,
}: Readonly<{
    icon: IconComponent;
    label: string;
    disabled: boolean;
    onClick: () => void;
}>) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            aria-label={label}
            className={cn(
                iconButtonVariants(),
                'size-13 flex-none bg-secondary text-foreground disabled:pointer-events-none disabled:opacity-60',
            )}
        >
            <Icon icon={icon} width={20} aria-hidden />
        </button>
    );
}

const THUMBNAIL_CLASS =
    'flex h-15 max-w-13 flex-[1_0_2.75rem] items-center justify-center rounded-md border';

function Thumbnail({
    label,
    state,
    selected,
    checker,
    onSelect,
}: Readonly<{
    label: string;
    state: PrintState;
    selected: boolean;
    checker: React.CSSProperties | undefined;
    onSelect: () => void;
}>) {
    const showing = state.print ?? state.previous;

    return (
        <button
            type="button"
            onClick={onSelect}
            aria-label={label}
            aria-pressed={selected}
            title={label}
            className={cn(
                THUMBNAIL_CLASS,
                'focus-ring pressable overflow-hidden border-border transition',
                checker !== undefined && 'p-1.5',
                selected &&
                    'outline-2 outline-offset-2 outline-icon-accent outline-solid',
            )}
            style={checker}
        >
            {showing === null ? (
                <span className="skeleton size-full" aria-hidden />
            ) : (
                <img
                    src={showing.url}
                    alt=""
                    className={cn(
                        'size-full',
                        checker === undefined
                            ? 'object-cover'
                            : 'object-contain',
                    )}
                />
            )}
        </button>
    );
}

/** A style the run cannot fill, greyed out in the picker with the reason as its name. */
function UnavailableThumbnail({
    label,
    reason,
}: Readonly<{ label: string; reason: string }>) {
    return (
        <button
            type="button"
            aria-label={`${label}: ${reason}`}
            aria-disabled
            title={reason}
            className={cn(
                THUMBNAIL_CLASS,
                'cursor-not-allowed border-dashed border-border-strong bg-muted text-text-3 opacity-60',
            )}
        >
            <Icon icon={ChartColumn} width={18} aria-hidden />
        </button>
    );
}

/**
 * The sticker on its checkerboard. The board is the popup's, behind the
 * transparent print, so it never reaches the exported file.
 */
function StickerPreview({
    label,
    state,
    onRetry,
}: Readonly<{
    label: string;
    state: PrintState;
    onRetry: () => void;
}>) {
    const showing = state.print ?? state.previous;

    if (state.failed) return <PrintFailed onRetry={onRetry} />;
    if (showing === null) {
        return <div className="skeleton size-full rounded-md" aria-hidden />;
    }

    return (
        <img
            src={showing.url}
            alt={`${label} sticker`}
            className={cn(
                'max-h-full max-w-full object-contain transition-opacity',
                state.print === null ? 'opacity-[0.34]' : '',
            )}
        />
    );
}

function PrintFailed({ onRetry }: Readonly<{ onRetry: () => void }>) {
    return (
        <div className="flex size-full flex-col items-center justify-center gap-3 rounded-md border border-dashed border-line-strong bg-muted p-5 text-center">
            <p className="max-w-[22ch] text-sm leading-normal text-foreground">
                couldn&apos;t make the print.
            </p>
            <p className="text-xs text-text-3">
                the run is fine, the image isn&apos;t.
            </p>
            <button
                type="button"
                onClick={onRetry}
                className="focus-ring pressable type-label min-h-11 rounded-full border border-border-strong bg-card px-4 text-foreground"
            >
                try again
            </button>
        </div>
    );
}

/**
 * The card preview. A print already drawn paints straight away; a new tuple
 * keeps the previous print on screen under a progress bar rather than blanking
 * it, and only a first draw with nothing to show gets a skeleton.
 */
function PrintSlot({
    label,
    state,
    onRetry,
}: Readonly<{
    label: string;
    state: PrintState;
    onRetry: () => void;
}>) {
    const showing: Print | null = state.print ?? state.previous;

    if (state.failed) return <PrintFailed onRetry={onRetry} />;
    if (showing === null) {
        return (
            <div
                className="skeleton aspect-[4/5] h-full rounded-panel"
                aria-hidden
            />
        );
    }

    return (
        <div className="relative flex h-full max-w-full items-center">
            <img
                src={showing.url}
                alt={`${label} print`}
                className={cn(
                    'block max-h-full max-w-full rounded-panel transition-opacity',
                    state.print === null ? 'opacity-[0.34]' : '',
                )}
            />
            {state.print === null && (
                <div className="absolute inset-x-0 bottom-0 h-[3px] bg-muted">
                    <span className="block h-full w-[62%] rounded-full bg-icon-accent" />
                </div>
            )}
        </div>
    );
}
