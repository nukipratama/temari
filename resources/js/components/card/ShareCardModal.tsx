import {
    Award,
    ChartColumn,
    Cloud,
    Copy,
    Download,
    Heart,
    Mountain,
    Share,
    X,
} from 'lucide-react';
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
    /** Temari's share caption. It rides along as the share sheet's text; the one-liner sticker prints it. */
    quote: string | null;
}

const STYLE_LABELS: Record<CardStyle | StickerStyle, string> = {
    broadsheet: 'broadsheet',
    ticket: 'ticket',
    topo: 'topo plate',
    splits: 'splits',
    stats: 'stats column',
    route: 'route + stats',
    figure: 'big figure',
    trace: 'trace + mark',
    line: 'one-liner',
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

const FACT_CHIPS: Array<{
    key: keyof CardOptions;
    label: string;
    icon: IconComponent;
}> = [
    { key: 'hr', label: 'HR', icon: Heart },
    { key: 'elevation', label: 'elevation', icon: Mountain },
    { key: 'weather', label: 'weather', icon: Cloud },
    { key: 'badges', label: 'badges', icon: Award },
];

/**
 * The share popup: a bottom sheet at phone width, a centred dialog on a
 * desktop. A card/sticker switch in the header, one large preview with a
 * thumbnail picker under it, the sticker ink and the optional-fact chips,
 * and an action bar pinned at the foot with copy image as its lead.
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
    const [cardStyle, setCardStyle] = useState<CardStyle>('broadsheet');
    const [stickerStyle, setStickerStyle] = useState<StickerStyle>('stats');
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
    const shownSticker = styles.includes(stickerStyle) ? stickerStyle : 'stats';
    const style = sticker ? shownSticker : cardStyle;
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
                    return;
                } catch {
                    // fall through to the URL share
                }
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
                'panel-reveal fixed inset-x-0 bottom-0 z-[51] flex max-h-[96dvh] flex-col overflow-y-auto rounded-t-2xl bg-card pt-2 text-card-foreground shadow-e4',
                'min-[900px]:inset-x-auto min-[900px]:bottom-auto min-[900px]:left-1/2 min-[900px]:top-1/2 min-[900px]:w-[480px] min-[900px]:max-h-[94dvh] min-[900px]:-translate-x-1/2 min-[900px]:-translate-y-1/2 min-[900px]:rounded-2xl min-[900px]:pt-0',
                '[--print-h:372px] min-[900px]:[--print-h:486px]',
            )}
        >
            <div className="flex items-center gap-2.5 px-[18px] pb-2 pt-2.5 min-[900px]:px-[22px] min-[900px]:pt-4">
                <div className="min-w-0 flex-1">
                    <div className="text-label-micro text-text-3">share</div>
                    <div className="truncate font-serif text-xl italic leading-tight tracking-tight">
                        {card.name}
                    </div>
                </div>
                <ToggleGroup
                    value={kind}
                    onValueChange={setKind}
                    size="md"
                    aria-label="print kind"
                    className="flex-none flex-nowrap"
                >
                    {PRINT_KINDS.map((option) => (
                        <ToggleGroupItem key={option} value={option}>
                            {option}
                        </ToggleGroupItem>
                    ))}
                </ToggleGroup>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="close"
                    className={cn(
                        iconButtonVariants(),
                        'flex-none border border-border',
                    )}
                >
                    <Icon icon={X} width={15} aria-hidden />
                </button>
            </div>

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
                    'focus-ring mx-[18px] flex touch-pan-y items-center justify-center min-[900px]:mx-[22px]',
                    sticker
                        ? 'h-[300px] rounded-xl p-5 min-[900px]:h-[380px]'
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
                className="mx-[18px] mt-3 flex gap-2 min-[900px]:mx-[22px]"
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
                <p className="mx-[18px] mt-2 flex items-center gap-1.5 text-xs text-text-3 min-[900px]:mx-[22px]">
                    <Icon icon={ChartColumn} width={13} aria-hidden />
                    splits are off: {splitsOff}
                </p>
            )}

            {sticker && (
                <div className="mx-[18px] mt-3.5 min-[900px]:mx-[22px]">
                    <ToggleGroup
                        value={ink}
                        onValueChange={setInk}
                        size="md"
                        aria-label="ink"
                        className="flex-nowrap *:flex-1"
                    >
                        {STICKER_INKS.map((option) => (
                            <ToggleGroupItem key={option} value={option}>
                                <span
                                    aria-hidden
                                    className="size-3.5 rounded-full border border-border-strong"
                                    style={{
                                        backgroundColor:
                                            STICKER_INK_HEX[option],
                                    }}
                                />
                                {option} ink
                            </ToggleGroupItem>
                        ))}
                    </ToggleGroup>
                </div>
            )}

            {chips.length > 0 && (
                <div className="mx-[18px] mt-3.5 flex flex-wrap justify-center gap-[7px] min-[900px]:mx-[22px]">
                    {chips.map(({ key, label, icon }) => (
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
                                'focus-ring pressable inline-flex items-center gap-1.5 rounded-full border py-1.5 pl-2.5 pr-3 text-[0.78125rem] transition',
                                facts[key]
                                    ? 'border-foreground bg-secondary font-semibold text-foreground'
                                    : 'border-border font-medium text-text-3',
                            )}
                        >
                            <Icon icon={icon} width={14} aria-hidden />
                            {label}
                        </button>
                    ))}
                </div>
            )}

            <div className="sticky bottom-0 mt-4 border-t border-border bg-card px-[18px] pb-[max(0.875rem,env(safe-area-inset-bottom))] pt-3 min-[900px]:px-[22px] min-[900px]:pb-5">
                <div className="flex items-center gap-2">
                    <PillButton
                        tone="horizon"
                        onClick={() => void handleCopy()}
                        disabled={!ready}
                        className="flex-1 justify-center py-3.5 text-base font-semibold disabled:opacity-40"
                    >
                        <Icon icon={Copy} width={18} aria-hidden />
                        copy image
                    </PillButton>
                    <IconAction
                        icon={Share}
                        label="share"
                        disabled={!ready}
                        onClick={() => void handleShare()}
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
                            'mt-2.5 text-center font-sans text-xs',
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
                'size-12 flex-none border border-border disabled:opacity-40',
            )}
        >
            <Icon icon={icon} width={18} aria-hidden />
        </button>
    );
}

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
                'focus-ring pressable flex aspect-[6/7] w-12 min-w-0 shrink items-center justify-center overflow-hidden rounded-md border p-1 transition',
                selected
                    ? 'border-foreground ring-2 ring-horizon'
                    : 'border-border',
            )}
            style={checker}
        >
            {showing === null ? (
                <span className="skeleton size-full" aria-hidden />
            ) : (
                <img
                    src={showing.url}
                    alt=""
                    className="max-h-full max-w-full object-contain"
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
            className="flex aspect-[6/7] w-12 min-w-0 shrink cursor-not-allowed items-center justify-center rounded-md border border-dashed border-border-strong bg-muted text-text-3 opacity-60"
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
                className="focus-ring pressable rounded-full border border-border-strong bg-card px-4 py-2 text-[0.8125rem] font-semibold text-foreground"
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
                className="skeleton aspect-[1080/1500] h-full rounded-md"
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
                    'block max-h-full max-w-full rounded-md shadow-e3 transition-opacity',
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
