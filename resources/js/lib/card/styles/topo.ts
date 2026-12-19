import type { PrintFacts } from '@/lib/card/facts';

import {
    CITRUS,
    CREAM,
    HORIZON,
    HORIZON_INK,
    INK,
    INK_2,
    INK_3,
    SURFACE_ELEV,
} from '@/lib/card/palette';
import {
    badgesLine,
    drawRoute,
    headingOf,
    MONO_BOLD,
    placeLine,
    rarityTag,
    routeIn,
    statRow,
} from '@/lib/card/styles/parts';
import {
    cardDoc,
    circle,
    closedLoop,
    filledCells,
    fitSize,
    group,
    line,
    lockup,
    measure,
    num,
    path,
    rect,
    serialSeed,
    text,
    truncate,
    type CardDrawing,
} from '@/lib/card/svg';
import { CARD_WIDTH, type Cell } from '@/lib/card/types';

const MARGIN = 60;

interface Plate {
    x: number;
    y: number;
    width: number;
    inner: number;
    innerWidth: number;
}

interface MapBox {
    top: number;
    height: number;
}

/**
 * Style C — TOPO PLATE, the relief plate. A cream plate whose map is a
 * lime-tinted hypsometric relief under the route in ink, then three big mono
 * figures and a lockup foot.
 *
 * A PR earns a round "new best" stamp, and a route-less run a flat grid with
 * no relief. Rarity escalates through the survey itself: a rarity border from
 * uncommon, heavier from rare; the relief tinted in the rarity hue from epic;
 * and a certified stamp at legendary.
 */
export function renderTopoPlate(facts: PrintFacts): CardDrawing {
    const rare = facts.level >= 2;
    const plate: Plate = {
        x: MARGIN,
        y: 0,
        width: CARD_WIDTH - 2 * MARGIN,
        inner: MARGIN + 50,
        innerWidth: CARD_WIDTH - 2 * MARGIN - 100,
    };
    const map: MapBox = { top: plate.y + 110, height: 760 };
    const content = figures(facts, plate, map.top + map.height);
    const lockupY = content.bottom + 60;
    const height = lockupY + 50 - plate.y;
    const border = rare ? 2 + 4 * Math.min(facts.level - 1, 2) : 4;

    let out = rect(plate.x, plate.y, plate.width, height, {
        fill: SURFACE_ELEV,
        stroke: rare ? facts.rarityHex : INK,
        strokeWidth: border,
    });
    out += heading(facts, plate);
    out += relief(facts, plate, map);
    out += content.svg;
    out += foot(facts, plate, lockupY);

    return cardDoc(
        {
            x: plate.x - border / 2,
            y: plate.y - border / 2,
            width: plate.width + border,
            height: height + border,
        },
        out,
        clip(plate, map),
    );
}

function heading(facts: PrintFacts, plate: Plate): string {
    const size = 30;
    const dateSize = 24;
    const font = { weight: 700, tracking: 4 };
    const right = plate.inner + plate.innerWidth;
    const room =
        plate.innerWidth -
        measure(facts.dateLong, dateSize, { tracking: 2 }) -
        40;

    return (
        text(
            truncate(headingOf(facts), size, room, font),
            plate.inner,
            headingBaseline(plate),
            size,
            INK,
            font,
        ) +
        text(facts.dateLong, right, headingBaseline(plate), dateSize, INK_3, {
            tracking: 2,
            anchor: 'end',
        }) +
        rarityTag(facts, right, tagBaseline(plate), 24)
    );
}

function tagBaseline(plate: Plate): number {
    return plate.y + 108;
}

function headingBaseline(plate: Plate): number {
    return plate.y + 70;
}

function clip(plate: Plate, map: MapBox): string {
    return `<clipPath id="relief"><rect x="${num(plate.inner)}" y="${num(map.top)}" width="${num(plate.innerWidth)}" height="${num(map.height)}" rx="20"/></clipPath>`;
}

function relief(facts: PrintFacts, plate: Plate, map: MapBox): string {
    const cx = plate.inner + plate.innerWidth * 0.5;
    const cy = map.top + map.height * 0.52;
    const route = routeIn(
        facts,
        plate.inner + 70,
        map.top + 60,
        plate.innerWidth - 140,
        map.height - 120,
    );

    let terrain = rect(plate.inner, map.top, plate.innerWidth, map.height, {
        fill: CREAM,
    });
    terrain += route === null ? grid(plate, map) : rings(facts, plate, map);

    let svg = group(terrain, { clip: 'url(#relief)' });
    svg +=
        route === null
            ? unsurveyed(cx, cy)
            : drawRoute(route, INK, map.height > 600 ? 11 : 9, {
                  casing: SURFACE_ELEV,
              });

    const stampX = plate.inner + plate.innerWidth - 110;
    const stampY = map.top + map.height - 110;
    if (facts.form === 'pr') {
        svg += surveyStamp(
            'NEW BEST',
            `${facts.km} KM`,
            stampX,
            stampY,
            CITRUS,
        );
    } else if (facts.level >= 5) {
        svg += surveyStamp(
            'CERTIFIED',
            facts.rarityLabel.toUpperCase(),
            stampX,
            stampY,
            facts.rarityInk,
        );
    }

    return svg;
}

/** The relief: nine rings in lime, tinted in the rarity hue from epic. */
function rings(facts: PrintFacts, plate: Plate, map: MapBox): string {
    const seed = serialSeed(facts.serial);
    const count = 9;
    const tinted = facts.level >= 4;
    let svg = '';

    for (let i = count; i >= 1; i--) {
        const k = i / count;
        svg += path(
            closedLoop(
                plate.inner + plate.innerWidth * 0.5,
                map.top + map.height * 0.52,
                plate.innerWidth * 0.7 * k,
                map.height * 0.72 * k,
                seed + i,
                0.15,
            ),
            {
                fill: tinted ? facts.rarityHex : HORIZON,
                opacity: 0.1 + (1 - k) * 0.45,
                stroke: tinted ? facts.rarityInk : HORIZON_INK,
                strokeWidth: 1.5,
                strokeOpacity: 0.35,
            },
        );
    }

    return svg;
}

/** No trace: a flat survey grid with no relief. */
function grid(plate: Plate, map: MapBox): string {
    const step = 60;
    const right = plate.inner + plate.innerWidth;
    const bottom = map.top + map.height;
    let svg = '';

    for (let x = plate.inner + step; x < right; x += step) {
        svg += line(x, map.top, x, bottom, INK_3, { opacity: 0.25 });
    }
    for (let y = map.top + step; y < bottom; y += step) {
        svg += line(plate.inner, y, right, y, INK_3, { opacity: 0.25 });
    }

    return svg;
}

/** No trace: the flat grid, labelled as never surveyed. */
function unsurveyed(cx: number, cy: number): string {
    const label = 'UNSURVEYED';
    const size = 34;
    const font = { weight: 700, tracking: 10 };
    const width = measure(label, size, font) + 60;

    return (
        rect(cx - width / 2, cy - 40, width, 80, {
            fill: SURFACE_ELEV,
            stroke: INK,
            strokeWidth: 3,
        }) + text(label, cx, cy + 12, size, INK, { ...font, anchor: 'middle' })
    );
}

function surveyStamp(
    title: string,
    value: string,
    cx: number,
    cy: number,
    ink: string,
): string {
    return group(
        circle(0, 0, 82, { fill: SURFACE_ELEV, stroke: ink, strokeWidth: 5 }) +
            circle(0, 0, 70, { stroke: ink, strokeWidth: 2 }) +
            text(title, 0, -8, 22, ink, {
                weight: 800,
                tracking: 3,
                anchor: 'middle',
            }) +
            text(value, 0, 26, 20, ink, {
                weight: 700,
                tracking: 2,
                anchor: 'middle',
            }),
        { transform: `translate(${num(cx)} ${num(cy)}) rotate(-12)` },
    );
}

/** The three big figures, the small stat row and the badges; returns where they end. */
function figures(
    facts: PrintFacts,
    plate: Plate,
    mapBottom: number,
): { svg: string; bottom: number } {
    const top = mapBottom + 90;
    const big: Cell[] =
        facts.form === 'race'
            ? [
                  ['FINISH', facts.time],
                  ['KM', facts.km],
                  ['PACE', facts.pace],
              ]
            : [
                  ['KM', facts.km],
                  ['TIME', facts.time],
                  ['PACE', facts.pace],
              ];
    const step = plate.innerWidth / 3;
    const size = Math.min(
        ...big.map(([, value]) =>
            fitSize(value, 120, step - 24, {
                ...MONO_BOLD,
                tracking: -4,
            }),
        ),
    );

    let svg = big
        .map(
            ([label, value], i) =>
                text(label, plate.inner + i * step, top, 24, INK_3, {
                    tracking: 4,
                }) +
                text(
                    value,
                    plate.inner + i * step - 4,
                    top + size * 0.95,
                    size,
                    INK,
                    {
                        ...MONO_BOLD,
                        tracking: -size * 0.04,
                    },
                ),
        )
        .join('');

    svg += statRow(
        filledCells([
            ['AVG HR', facts.heartRate ?? ''],
            ['CLIMB', facts.elevation === null ? '' : `${facts.elevation} m`],
            ['START', facts.clock],
        ]),
        plate.inner,
        top + 200,
        plate.innerWidth,
        { label: 20, value: 40 },
        { label: INK_3, value: INK_2 },
    );
    const badges = badgesLine(
        facts,
        plate.inner,
        top + 320,
        22,
        plate.innerWidth,
        HORIZON_INK,
    );

    return {
        svg: svg + badges,
        bottom: top + (badges === '' ? 200 + 40 * 1.15 : 320),
    };
}

function foot(facts: PrintFacts, plate: Plate, y: number): string {
    const mark = lockup(plate.inner, y, 56, INK);
    const size = 22;
    const tracking = 3;

    return (
        mark.svg +
        text(
            placeLine(
                facts,
                [],
                size,
                plate.innerWidth - mark.width - 60,
                tracking,
            ),
            plate.inner + plate.innerWidth,
            y + 8,
            size,
            INK_3,
            { tracking, anchor: 'end' },
        )
    );
}
