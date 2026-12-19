import type { PrintFacts } from '@/lib/card/facts';

import {
    CREAM,
    HORIZON,
    HORIZON_INK,
    INK,
    INK_3,
    SKY_DEEP,
} from '@/lib/card/palette';
import {
    badgesLine,
    CARD_FOOT,
    CARD_TOP,
    drawRoute,
    FIGURE,
    headingOf,
    heroCells,
    heroOf,
    placeLine,
    rarityTag,
    routeIn,
    routeReach,
    statRow,
    TAG_CLEAR,
} from '@/lib/card/styles/parts';
import {
    cardDoc,
    fitSize,
    group,
    lockup,
    measure,
    num,
    rect,
    text,
    truncate,
    type CardDrawing,
} from '@/lib/card/svg';
import { CARD_WIDTH } from '@/lib/card/types';

const MARGIN = 80;
const EDGE = 14;

/**
 * Style A — BROADSHEET, the lime block. A full-bleed brand-lime field over a
 * cream foot, the Fraunces figure straddling the fold, the route drawn in ink
 * on the field. The lockup sits on the cream foot, where the mark's lime outer
 * arc still shows.
 *
 * A PR makes the finish time the hero and stamps the field "new best".
 * Rarity escalates by additive chrome: the rarity word from uncommon, the
 * route in the rarity colour between rarity edge bars from epic, and a rarity
 * wash over the foot at legendary.
 */
export function renderBroadsheet(facts: PrintFacts): CardDrawing {
    const width = CARD_WIDTH;
    const fold = CARD_TOP + 760;
    const figure = hero(facts, fold);
    const lockupY = figure.bottom + 96;
    const height = Math.round(lockupY + 24 + CARD_FOOT);

    let out = rect(0, 0, width, height, { fill: CREAM });
    if (facts.level >= 5) {
        out += rect(0, fold, width, height - fold, {
            fill: facts.rarityHex,
            opacity: 0.1,
        });
    }
    out += rect(0, 0, width, fold, { fill: HORIZON });
    if (facts.level >= 4) {
        out += rect(0, 0, EDGE, fold, { fill: facts.rarityHex });
        out += rect(width - EDGE, 0, EDGE, fold, { fill: facts.rarityHex });
    }

    out += heading(facts);
    out += fieldBody(facts, fold);
    out += figure.svg;
    out += foot(facts, lockupY);

    return cardDoc({ x: 0, y: 0, width, height }, out);
}

function heading(facts: PrintFacts): string {
    const y = HEADING_BASELINE;
    const size = 32;
    const dateSize = 28;
    const font = { weight: 700, tracking: 4 };
    const dateFont = { tracking: 2 };
    const room =
        CARD_WIDTH -
        2 * MARGIN -
        measure(facts.dateLong, dateSize, dateFont) -
        40;

    return (
        text(
            truncate(headingOf(facts), size, room, font),
            MARGIN,
            y,
            size,
            SKY_DEEP,
            font,
        ) +
        text(facts.dateLong, CARD_WIDTH - MARGIN, y, dateSize, SKY_DEEP, {
            ...dateFont,
            anchor: 'end',
        }) +
        rarityTag(facts, CARD_WIDTH - MARGIN, TAG_BASELINE, dateSize)
    );
}

/** The route in whatever room the field has left under the heading. */
function fieldBody(facts: PrintFacts, fold: number): string {
    let top = CARD_TOP + 90;
    const bottom = CARD_TOP + 500;
    const routeWidth = 13;

    if (facts.level >= 2) {
        top = Math.max(top, TAG_BASELINE + TAG_CLEAR + routeReach(routeWidth));
    }

    const inset = MARGIN + 60;
    const route = routeIn(
        facts,
        inset,
        top,
        CARD_WIDTH - 2 * inset,
        Math.max(bottom - top, 80),
    );

    const record =
        facts.form === 'pr' ? stamp(CARD_WIDTH - 260, top + 50, 1) : '';
    if (route === null) {
        return noRoute(top, Math.min(bottom, fold - 120)) + record;
    }

    const ink = facts.level >= 4 ? facts.rarityHex : SKY_DEEP;

    return drawRoute(route, ink, routeWidth) + record;
}

const TAG_BASELINE = CARD_TOP + 88;
const HEADING_BASELINE = TAG_BASELINE - 48;

function stamp(cx: number, cy: number, scale: number): string {
    return group(
        rect(-140, -44, 280, 88, {
            stroke: SKY_DEEP,
            strokeWidth: 6,
            radius: 10,
        }) +
            text('NEW BEST', 0, 16, 42, SKY_DEEP, {
                weight: 800,
                tracking: 6,
                anchor: 'middle',
            }),
        {
            transform: `translate(${num(cx)} ${num(cy)}) rotate(-6) scale(${num(scale)})`,
        },
    );
}

/** No trace: the route's room becomes a dashed frame marked "no GPS". */
function noRoute(top: number, bottom: number): string {
    const height = bottom - top - 20;

    return (
        rect(MARGIN + 60, top + 10, CARD_WIDTH - 2 * MARGIN - 120, height, {
            stroke: SKY_DEEP,
            strokeWidth: 4,
            dash: '14 14',
            radius: 24,
        }) +
        text(
            'NO GPS',
            CARD_WIDTH / 2,
            top + 10 + height / 2 + 14,
            40,
            SKY_DEEP,
            { weight: 700, tracking: 10, anchor: 'middle' },
        )
    );
}

/** The figure across the fold, the stat row under it and the badges; returns where they end. */
function hero(
    facts: PrintFacts,
    fold: number,
): { svg: string; bottom: number } {
    const timed = facts.form === 'race' || facts.form === 'pr';
    const { value, km } = heroOf(facts, timed);
    const size = fitSize(value, 500, CARD_WIDTH - 100, FIGURE);
    const base = fold + size * 0.3;
    const below = base + 70;
    const statsY = below + 110;

    let svg = text(value, CARD_WIDTH / 2, base, size, SKY_DEEP, {
        ...FIGURE,
        anchor: 'middle',
    });
    if (km) {
        svg += text('KILOMETRES', CARD_WIDTH - MARGIN, below, 30, INK_3, {
            weight: 700,
            tracking: 8,
            anchor: 'end',
        });
    }
    svg += statRow(
        heroCells(facts, timed),
        MARGIN,
        statsY,
        CARD_WIDTH - 2 * MARGIN,
        { label: 24, value: 62 },
        { label: INK_3, value: INK },
    );
    const badges = badgesLine(
        facts,
        MARGIN,
        statsY + 180,
        24,
        CARD_WIDTH - 2 * MARGIN,
        HORIZON_INK,
    );

    return {
        svg: svg + badges,
        bottom: badges === '' ? statsY + 62 * 1.15 : statsY + 180,
    };
}

function foot(facts: PrintFacts, y: number): string {
    const mark = lockup(MARGIN, y, 56, INK);
    const size = 22;

    return (
        mark.svg +
        text(
            placeLine(
                facts,
                [facts.serial],
                size,
                CARD_WIDTH - 2 * MARGIN - mark.width - 40,
            ),
            CARD_WIDTH - MARGIN,
            y + 10,
            size,
            INK_3,
            { anchor: 'end', tracking: 2 },
        )
    );
}
