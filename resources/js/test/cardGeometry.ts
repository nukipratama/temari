import polylineCodec from '@mapbox/polyline';

/** A route that runs the full height of whatever box it is fitted to, so its top point sits on the box top. */
export const TALL_ROUTE = polylineCodec.encode([
    [0, 0],
    [0.01, 0.0001],
]);

export function routeTop(svg: string, strokeWidth: number): number {
    const d =
        new RegExp(
            `<path d="([^"]+)" fill="none" stroke="[^"]+" stroke-width="${strokeWidth}"`,
        ).exec(svg)?.[1] ?? '';

    return Math.min(
        ...[...d.matchAll(/[ML][\d.]+,([\d.]+)/g)].map((m) => Number(m[1])),
    );
}

export function tagBaseline(svg: string, word: string): number {
    return Number(
        new RegExp(`<text x="[\\d.]+" y="([\\d.]+)"[^>]*>[^<]*${word}<`).exec(
            svg,
        )?.[1],
    );
}

/** The top of the voice line: its first Fraunces row's baseline less the 0.8em it is set below its top. */
export function voiceTop(svg: string): number {
    const match =
        /<text x="[\d.]+" y="([\d.]+)" font-family="Fraunces" font-size="([\d.]+)"/.exec(
            svg,
        );

    return Number(match?.[1]) - Number(match?.[2]) * 0.8;
}
