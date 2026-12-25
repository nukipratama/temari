import type { PrintFacts } from '@/lib/card/facts';

import { CREAM, PRINT_TONES, SKY } from '@/lib/card/palette';
import {
    CARD_HEIGHT,
    header,
    routeIn,
    summary,
    type Paint,
} from '@/lib/card/styles/parts';
import {
    cardDoc,
    closedLoop,
    group,
    num,
    path,
    rect,
    serialSeed,
    type CardDrawing,
} from '@/lib/card/svg';
import { CARD_WIDTH } from '@/lib/card/types';

const MAP_HEIGHT = 884;
const ROUTE_TOP = 180;
const ROUTE_WIDTH = 18;
const CONTOURS = [1, 0.8, 0.6, 0.4];

/** The route big over contours in the run's colour, the figure and its facts on paper under it. */
export function renderMap(facts: PrintFacts): CardDrawing {
    const tone = PRINT_TONES[facts.tone];
    const paint: Paint = {
        ink: SKY,
        pillFill: tone.ground,
        pillInk: tone.ink,
    };
    const box = { x: 0, y: 0, width: CARD_WIDTH, height: CARD_HEIGHT };
    const side = MAP_HEIGHT - ROUTE_TOP - 70;
    const route = routeIn(facts, 80, ROUTE_TOP, CARD_WIDTH - 160, side);
    const seed = serialSeed(facts.serial);
    const contours = CONTOURS.map((k, i) =>
        path(
            closedLoop(
                CARD_WIDTH / 2,
                ROUTE_TOP + side / 2,
                500 * k,
                400 * k,
                seed + i,
            ),
            { fill: tone.ground, opacity: 0.13 },
        ),
    ).join('');

    return cardDoc(
        box,
        rect(0, 0, CARD_WIDTH, CARD_HEIGHT, { fill: CREAM }) +
            rect(0, 0, CARD_WIDTH, MAP_HEIGHT, {
                fill: tone.ground,
                opacity: 0.1,
            }) +
            group(contours, { clip: 'url(#map)' }) +
            (route === null
                ? ''
                : path(route.d, {
                      stroke: tone.onPaper,
                      strokeWidth: ROUTE_WIDTH,
                  })) +
            header(facts, facts.date, paint) +
            summary(facts, paint).svg,
        `<clipPath id="map"><rect x="0" y="0" width="${CARD_WIDTH}" height="${num(MAP_HEIGHT)}"/></clipPath>`,
    );
}
