import { statCells, tracePoints, type PrintFacts } from '@/lib/card/facts';
import { DISPLAY, MONO } from '@/lib/card/palette';
import {
    circle,
    filledCells,
    fitSize,
    joinWithin,
    path,
    polylinePath,
    text,
    type Font,
    type Point,
} from '@/lib/card/svg';
import {
    SAFE_BOTTOM,
    SAFE_TOP,
    cardHeight,
    type CardAspect,
    type Cell,
} from '@/lib/card/types';

/** The pieces the three styles compose from: frame, hero, stat row and route. */

export interface Frame {
    height: number;
    top: number;
    bottom: number;
    story: boolean;
}

const FEED_INSET = 64;

export function frame(aspect: CardAspect): Frame {
    const height = cardHeight(aspect);

    return aspect === 'story'
        ? { height, top: SAFE_TOP, bottom: SAFE_BOTTOM, story: true }
        : {
              height,
              top: FEED_INSET,
              bottom: height - FEED_INSET,
              story: false,
          };
}

export const FIGURE: Font = { family: DISPLAY, weight: 600, italic: true };
export const MONO_BOLD: Font = { family: MONO, weight: 700 };

/** The figure the form earns: finish time when `timed` (a race, by default), distance otherwise. */
export function heroOf(
    facts: PrintFacts,
    timed = facts.form === 'race',
): { value: string; km: boolean } {
    return timed
        ? { value: facts.time, km: false }
        : { value: facts.km, km: true };
}

/** The stat row under the hero; a timed hero spends the time cell on distance. */
export function heroCells(
    facts: PrintFacts,
    timed = facts.form === 'race',
): Cell[] {
    const cells = statCells(facts);
    if (!timed) return filledCells(cells);

    return filledCells([['DISTANCE', `${facts.km} km`], ...cells.slice(1)]);
}

/** The run's heading: the race name on a race, the run kind otherwise. */
export function headingOf(facts: PrintFacts): string {
    return facts.form === 'race' && facts.raceName !== null
        ? facts.raceName
        : facts.kind;
}

export function statRow(
    cells: Cell[],
    x: number,
    y: number,
    width: number,
    sizes: { label: number; value: number },
    colours: { label: string; value: string },
): string {
    if (cells.length === 0) return '';

    const step = width / cells.length;

    return cells
        .map(([label, value], i) => {
            const cx = x + i * step;
            const size = fitSize(value, sizes.value, step - 24, MONO_BOLD);

            return (
                text(label, cx, y, sizes.label, colours.label, {
                    tracking: 3,
                }) +
                text(
                    value,
                    cx,
                    y + sizes.value * 1.15,
                    size,
                    colours.value,
                    MONO_BOLD,
                )
            );
        })
        .join('');
}

/** The rarity word, printed from uncommon up. */
export function rarityTag(
    facts: PrintFacts,
    x: number,
    y: number,
    size: number,
): string {
    if (facts.level < 2) return '';

    return text(
        `${facts.raritySymbol} ${facts.rarityLabel.toUpperCase()}`,
        x,
        y,
        size,
        facts.rarityInk,
        { weight: 700, tracking: 3, anchor: 'end' },
    );
}

export function badgesLine(
    facts: PrintFacts,
    x: number,
    y: number,
    size: number,
    width: number,
    fill: string,
    anchor: 'start' | 'end' = 'start',
): string {
    const font = { tracking: 2 };

    return text(
        joinWithin(
            facts.badges.map((badge) => badge.toUpperCase()),
            '  ·  ',
            size,
            width,
            font,
        ),
        x,
        y,
        size,
        fill,
        { ...font, anchor },
    );
}

/** Place, then weather when it is switched on, joined whole within the budget. */
export function placeLine(
    facts: PrintFacts,
    extra: string[],
    size: number,
    width: number,
    tracking = 2,
): string {
    const parts = [facts.placeShort, ...extra];
    if (facts.weather !== null) parts.push(facts.weather.toUpperCase());

    return joinWithin(parts, ' · ', size, width, { tracking });
}

export interface Route {
    d: string;
    start: Point;
    end: Point;
}

/** The run's trace fitted into a box at x,y, or null when there is nothing to draw. */
export function routeIn(
    facts: PrintFacts,
    x: number,
    y: number,
    width: number,
    height: number,
): Route | null {
    const projected = tracePoints(facts.polyline, width, height);
    if (projected === null) return null;

    const points: Point[] = projected.map(([px, py]) => [px + x, py + y]);
    const start = points[0];
    const end = points.at(-1);
    if (start === undefined || end === undefined) return null;

    return { d: polylinePath(points), start, end };
}

/** Room kept between the rarity word's baseline and anything set under it. */
export const TAG_CLEAR = 12;

/** Room kept above and below the caption, the gap the cards leave between their own sections. */
export function captionGap(f: Frame): number {
    return f.story ? 40 : 32;
}

/** How far a drawn route reaches past its own points: the end ring's radius plus half its stroke. */
export function routeReach(width: number): number {
    return width * 1.85;
}

export function drawRoute(
    route: Route,
    colour: string,
    width: number,
    options: { casing?: string } = {},
): string {
    let svg = '';
    if (options.casing !== undefined) {
        svg += path(route.d, {
            stroke: options.casing,
            strokeWidth: width * 2.2,
        });
    }
    svg += path(route.d, { stroke: colour, strokeWidth: width });
    svg += circle(route.start[0], route.start[1], width * 1.1, {
        fill: colour,
    });
    svg += circle(route.end[0], route.end[1], width * 1.5, {
        stroke: colour,
        strokeWidth: width * 0.7,
        fill: options.casing ?? 'none',
    });

    return svg;
}
