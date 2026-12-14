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
    captionGap,
    drawRoute,
    FIGURE,
    frame,
    headingOf,
    heroCells,
    heroOf,
    placeLine,
    rarityTag,
    routeIn,
    routeReach,
    statRow,
    TAG_CLEAR,
    type Frame,
} from '@/lib/card/styles/parts';
import {
    doc,
    fitSize,
    fittedCaption,
    group,
    lockup,
    measure,
    num,
    rect,
    text,
    truncate,
    voiceLine,
} from '@/lib/card/svg';
import { CARD_WIDTH, type CardAspect } from '@/lib/card/types';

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
export function renderBroadsheet(
    facts: PrintFacts,
    aspect: CardAspect,
): string {
    const f = frame(aspect);
    const width = CARD_WIDTH;
    const fold = f.story ? f.top + 760 : 640;

    let out = rect(0, 0, width, f.height, { fill: CREAM });
    if (facts.level >= 5) {
        out += rect(0, fold, width, f.height - fold, {
            fill: facts.rarityHex,
            opacity: 0.1,
        });
    }
    out += rect(0, 0, width, fold, { fill: HORIZON });
    if (facts.level >= 4) {
        out += rect(0, 0, EDGE, fold, { fill: facts.rarityHex });
        out += rect(width - EDGE, 0, EDGE, fold, { fill: facts.rarityHex });
    }

    out += heading(facts, f);
    out += fieldBody(facts, f, fold);
    out += hero(facts, f, fold);
    out += foot(facts, f);

    return doc(width, f.height, out);
}

function heading(facts: PrintFacts, f: Frame): string {
    const y = headingBaseline(f);
    const size = f.story ? 32 : 28;
    const dateSize = f.story ? 28 : 24;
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
        rarityTag(facts, CARD_WIDTH - MARGIN, tagBaseline(f), dateSize)
    );
}

/** The voice line, when it is on, then the route in whatever room the field has left. */
function fieldBody(facts: PrintFacts, f: Frame, fold: number): string {
    let svg = '';
    let top = f.top + (f.story ? 90 : 70);
    const bottom = f.story ? f.top + 500 : f.top + 350;
    const tagged = facts.level >= 2;
    const routeWidth = f.story ? 13 : 11;

    if (facts.flavor !== null) {
        const gap = captionGap(f);
        top = Math.max(
            top,
            (tagged ? tagBaseline(f) : headingBaseline(f)) + gap,
        );
        const set = (value: string) =>
            voiceLine(
                value,
                MARGIN,
                top,
                CARD_WIDTH - 2 * MARGIN,
                SKY_DEEP,
                f.story ? 46 : 34,
                false,
            );
        const room = bottom - 80 - gap - routeReach(routeWidth) - top;
        const voice = set(
            fittedCaption(facts.flavor, (value) => set(value).height <= room),
        );
        svg += voice.svg;
        top += voice.height + gap + routeReach(routeWidth);
    }
    if (tagged) {
        top = Math.max(
            top,
            tagBaseline(f) + TAG_CLEAR + routeReach(routeWidth),
        );
    }

    const inset = f.story ? MARGIN + 60 : MARGIN + 160;
    const route = routeIn(
        facts,
        inset,
        top,
        CARD_WIDTH - 2 * inset,
        Math.max(bottom - top, 80),
    );

    const record =
        facts.form === 'pr'
            ? stamp(CARD_WIDTH - 260, top + 50, f.story ? 1 : 0.8)
            : '';
    if (route === null) {
        return svg + noRoute(f, top, Math.min(bottom, fold - 120)) + record;
    }

    const ink = facts.level >= 4 ? facts.rarityHex : SKY_DEEP;

    return svg + drawRoute(route, ink, routeWidth) + record;
}

function tagBaseline(f: Frame): number {
    return f.top + 88;
}

function headingBaseline(f: Frame): number {
    return tagBaseline(f) - 48;
}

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
function noRoute(f: Frame, top: number, bottom: number): string {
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
            f.story ? 40 : 32,
            SKY_DEEP,
            { weight: 700, tracking: 10, anchor: 'middle' },
        )
    );
}

function hero(facts: PrintFacts, f: Frame, fold: number): string {
    const timed = facts.form === 'race' || facts.form === 'pr';
    const { value, km } = heroOf(facts, timed);
    const size = fitSize(value, f.story ? 500 : 380, CARD_WIDTH - 100, FIGURE);
    const base = fold + size * 0.3;
    const below = base + (f.story ? 70 : 50);

    let svg = text(value, CARD_WIDTH / 2, base, size, SKY_DEEP, {
        ...FIGURE,
        anchor: 'middle',
    });
    if (km) {
        svg += text(
            'KILOMETRES',
            CARD_WIDTH - MARGIN,
            below,
            f.story ? 30 : 24,
            INK_3,
            { weight: 700, tracking: 8, anchor: 'end' },
        );
    }
    svg += statRow(
        heroCells(facts, timed),
        MARGIN,
        below + (f.story ? 110 : 70),
        CARD_WIDTH - 2 * MARGIN,
        { label: f.story ? 24 : 20, value: f.story ? 62 : 50 },
        { label: INK_3, value: INK },
    );
    if (f.story) {
        svg += badgesLine(
            facts,
            MARGIN,
            below + 290,
            24,
            CARD_WIDTH - 2 * MARGIN,
            HORIZON_INK,
        );
    }

    return svg;
}

function foot(facts: PrintFacts, f: Frame): string {
    const mark = lockup(
        MARGIN,
        f.bottom - (f.story ? 24 : 20),
        f.story ? 56 : 46,
        INK,
    );
    const size = f.story ? 22 : 20;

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
            f.bottom - (f.story ? 14 : 10),
            size,
            INK_3,
            { anchor: 'end', tracking: 2 },
        )
    );
}
