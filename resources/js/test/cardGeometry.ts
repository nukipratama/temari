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

/** The top of the lockup's drawn mark, the print's last mark: its outer arc's stroke starts 7 units into its 100-unit box. */
export function lockupTop(svg: string): number {
    const [, y = '0', scale = '0'] =
        [
            ...svg.matchAll(
                /<g transform="translate\([\d.]+ ([\d.]+)\) scale\(([\d.]+)\)"><g fill="none"/g,
            ),
        ].at(-1) ?? [];

    return Number(y) + 7 * Number(scale);
}

/** The baseline of the value a stat row sets under `label`. */
export function valueBaseline(svg: string, label: string): number {
    return Number(
        new RegExp(`>${label}</text><text x="[\\d.]+" y="([\\d.]+)"`).exec(
            svg,
        )?.[1],
    );
}
