import frauncesItalicUrl from '@fontsource-variable/fraunces/files/fraunces-latin-standard-italic.woff2?url';
import jetbrainsMonoUrl from '@fontsource-variable/jetbrains-mono/files/jetbrains-mono-latin-wght-normal.woff2?url';
import plusJakartaUrl from '@fontsource-variable/plus-jakarta-sans/files/plus-jakarta-sans-latin-wght-normal.woff2?url';

import { hasFact, hasRoute, hasSplits, printFacts } from '@/lib/card/facts';
import { DISPLAY, MONO, SANS } from '@/lib/card/palette';
import { renderBroadsheet } from '@/lib/card/styles/broadsheet';
import { renderSplits } from '@/lib/card/styles/splits';
import { renderSticker, STICKER_BOX } from '@/lib/card/styles/stickers';
import { renderTicket } from '@/lib/card/styles/ticket';
import { renderTopoPlate } from '@/lib/card/styles/topo';
import {
    ALL_FACTS,
    CARD_STYLES,
    CARD_WIDTH,
    cardHeight,
    STICKER_LONG_SIDE,
    STICKER_STYLES,
    type CardAspect,
    type CardFactsPayload,
    type CardOptions,
    type CardStyle,
    type PrintKind,
    type PrintTarget,
    type StickerInk,
    type StickerStyle,
} from '@/lib/card/types';

/**
 * One print, drawn in the browser: the chosen style composes an SVG at the
 * aspect's exact pixel size, and the canvas turns it into the PNG that share,
 * copy and download all hand out. Preview and export are the same bytes, so
 * there is one renderer again and nothing to drift.
 */

export interface Print {
    blob: Blob;
    /** Object URL for the blob. Revoked by whoever holds the memo. */
    url: string;
    width: number;
    height: number;
}

const RENDERERS = {
    broadsheet: renderBroadsheet,
    ticket: renderTicket,
    topo: renderTopoPlate,
    splits: renderSplits,
} as const;

/** Facts a style leaves off at an aspect, so the popup hides their chips there. */
const UNPRINTED: Partial<
    Record<`${CardStyle}:${CardAspect}`, Array<keyof CardOptions>>
> = {
    'broadsheet:feed': ['badges'],
    'topo:feed': ['hr', 'elevation', 'badges'],
    'splits:story': ['badges'],
    'splits:feed': ['badges'],
};

export function printsFact(
    target: PrintTarget,
    key: keyof CardOptions,
): boolean {
    if (target.kind === 'sticker') return false;

    return !(UNPRINTED[`${target.style}:${target.aspect}`] ?? []).includes(key);
}

const ROUTE_LED: ReadonlyArray<StickerStyle> = ['route', 'trace'];

/**
 * Every print of one kind at the current aspect or ink, in picker order. A
 * sticker whose route or line the run lacks is left out, and so is the splits
 * style of either kind when the run has no splits: the popup greys that one
 * out with its reason instead.
 */
export function printTargets(
    payload: CardFactsPayload,
    kind: PrintKind,
    aspect: CardAspect,
    ink: StickerInk,
): PrintTarget[] {
    const split = hasSplits(payload);
    if (kind === 'card') {
        return CARD_STYLES.filter((style) => split || style !== 'splits').map(
            (style) => ({ kind, style, aspect }),
        );
    }
    const routed = hasRoute(payload);

    return STICKER_STYLES.filter((style) => {
        if (style === 'line') return hasFact(payload, 'flavor');
        if (style === 'splitbars') return split;

        return routed || !ROUTE_LED.includes(style);
    }).map((style) => ({ kind, style, ink }));
}

/** The SVG a style draws for these facts, without the embedded font faces. */
export function buildCardSvg(
    payload: CardFactsPayload,
    options: CardOptions,
    style: CardStyle,
    aspect: CardAspect,
): string {
    return RENDERERS[style](printFacts(payload, options), aspect);
}

/**
 * An SVG loaded into an `Image` renders in its own document, which cannot see
 * the page's web fonts — naming the families is not enough, so the faces ride
 * along inside the file as data URLs. Fetched once and held, since the same
 * three faces serve every print.
 */
let embeddedFaces: Promise<string> | null = null;

async function dataUrl(url: string): Promise<string> {
    const response = await fetch(url);
    if (!response.ok) throw new Error(`font fetch failed: ${response.status}`);
    const buffer = new Uint8Array(await response.arrayBuffer());
    let binary = '';
    for (const byte of buffer) binary += String.fromCharCode(byte);

    return `data:font/woff2;base64,${btoa(binary)}`;
}

function face(
    family: string,
    style: 'normal' | 'italic',
    weight: string,
    src: string,
): string {
    return `@font-face{font-family:'${family}';font-style:${style};font-weight:${weight};src:url(${src}) format('woff2');}`;
}

async function fontFaces(): Promise<string> {
    embeddedFaces ??= (async () => {
        const [display, sans, mono] = await Promise.all([
            dataUrl(frauncesItalicUrl),
            dataUrl(plusJakartaUrl),
            dataUrl(jetbrainsMonoUrl),
        ]);

        return (
            face(DISPLAY, 'italic', '100 900', display) +
            face(SANS, 'normal', '200 800', sans) +
            face(MONO, 'normal', '100 800', mono)
        );
    })();

    try {
        return await embeddedFaces;
    } catch {
        embeddedFaces = null;
        return '';
    }
}

/** Test seam: forget the held faces between tests. */
export function resetEmbeddedFonts(): void {
    embeddedFaces = null;
}

function withFonts(svg: string, css: string): string {
    if (css === '') return svg;

    const open = svg.indexOf('>') + 1;

    return `${svg.slice(0, open)}<style>${css}</style>${svg.slice(open)}`;
}

function loadSvg(svg: string): Promise<HTMLImageElement> {
    return new Promise<HTMLImageElement>((resolve, reject) => {
        const source = URL.createObjectURL(
            new Blob([svg], { type: 'image/svg+xml;charset=utf-8' }),
        );
        const image = new Image();

        image.onload = () => {
            URL.revokeObjectURL(source);
            resolve(image);
        };
        image.onerror = () => {
            URL.revokeObjectURL(source);
            reject(new Error('svg failed to load'));
        };
        image.src = source;
    });
}

function canvasOf(
    width: number,
    height: number,
): [HTMLCanvasElement, CanvasRenderingContext2D] {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (ctx === null) throw new Error('no 2d context');

    return [canvas, ctx];
}

function toPrint(canvas: HTMLCanvasElement): Promise<Print> {
    return new Promise<Print>((resolve, reject) => {
        canvas.toBlob((blob) => {
            if (blob === null) {
                reject(new Error('canvas produced no png'));
                return;
            }
            resolve({
                blob,
                url: URL.createObjectURL(blob),
                width: canvas.width,
                height: canvas.height,
            });
        }, 'image/png');
    });
}

export interface Box {
    x: number;
    y: number;
    width: number;
    height: number;
}

/** The smallest box holding every pixel with any alpha, or null when nothing was drawn. */
export function contentBox(
    rgba: ArrayLike<number>,
    width: number,
    height: number,
): Box | null {
    let left = width;
    let top = height;
    let right = -1;
    let bottom = -1;
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            if ((rgba[(y * width + x) * 4 + 3] ?? 0) === 0) continue;
            if (x < left) left = x;
            if (x > right) right = x;
            if (y < top) top = y;
            if (y > bottom) bottom = y;
        }
    }
    if (right < 0) return null;

    return {
        x: left,
        y: top,
        width: right - left + 1,
        height: bottom - top + 1,
    };
}

export const STICKER_MARGIN = 24;

/** The output size for a content box scaled to the sticker's long side, inside a clear margin. */
export function stickerCrop(content: Box): {
    width: number;
    height: number;
    inner: Box;
} {
    const scale =
        (STICKER_LONG_SIDE - STICKER_MARGIN * 2) /
        Math.max(content.width, content.height);
    const inner = {
        x: STICKER_MARGIN,
        y: STICKER_MARGIN,
        width: Math.round(content.width * scale),
        height: Math.round(content.height * scale),
    };

    return {
        width: inner.width + STICKER_MARGIN * 2,
        height: inner.height + STICKER_MARGIN * 2,
        inner,
    };
}

const STICKER_SCALE = 2;

async function rasteriseSticker(svg: string, side: number): Promise<Print> {
    const image = await loadSvg(svg);
    const [full, fullCtx] = canvasOf(side, side);
    fullCtx.drawImage(image, 0, 0, side, side);

    const content = contentBox(
        fullCtx.getImageData(0, 0, side, side).data,
        side,
        side,
    );
    if (content === null) throw new Error('sticker drew nothing');

    const crop = stickerCrop(content);
    const [canvas, ctx] = canvasOf(crop.width, crop.height);
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(
        full,
        content.x,
        content.y,
        content.width,
        content.height,
        crop.inner.x,
        crop.inner.y,
        crop.inner.width,
        crop.inner.height,
    );

    return toPrint(canvas);
}

async function rasteriseCard(
    svg: string,
    width: number,
    height: number,
): Promise<Print> {
    const image = await loadSvg(svg);
    const [canvas, ctx] = canvasOf(width, height);
    ctx.drawImage(image, 0, 0, width, height);

    return toPrint(canvas);
}

/**
 * The PNG for one print. Waits on `document.fonts.ready` first: the measurement
 * the styles fit their boxes with reads the page's faces, and asking before
 * they load silently measures a fallback.
 */
export async function renderPrint(
    payload: CardFactsPayload,
    options: CardOptions,
    target: PrintTarget,
): Promise<Print> {
    await document.fonts?.ready;
    const faces = await fontFaces();

    if (target.kind === 'sticker') {
        const svg = renderSticker(
            printFacts(payload, ALL_FACTS),
            target.style,
            target.ink,
            STICKER_SCALE,
        );

        return rasteriseSticker(
            withFonts(svg, faces),
            STICKER_BOX * STICKER_SCALE,
        );
    }

    const svg = withFonts(
        buildCardSvg(payload, options, target.style, target.aspect),
        faces,
    );

    return rasteriseCard(svg, CARD_WIDTH, cardHeight(target.aspect));
}

/** The memo key: a print is fully described by its target and the facts it prints. */
export function printKey(target: PrintTarget, options: CardOptions): string {
    const facts = (
        ['hr', 'elevation', 'weather', 'badges', 'flavor'] as const
    ).map((key) => (options[key] && printsFact(target, key) ? '1' : '0'));

    return [
        target.kind,
        target.style,
        target.kind === 'card' ? target.aspect : target.ink,
        ...facts,
    ].join(':');
}
