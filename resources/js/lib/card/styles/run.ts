import type { PrintFacts } from '@/lib/card/facts';

import { PRINT_TONES } from '@/lib/card/palette';
import {
    CARD_HEIGHT,
    header,
    HEADER_Y,
    onGround,
    ring,
    summary,
} from '@/lib/card/styles/parts';
import { cardDoc, rect, type CardDrawing } from '@/lib/card/svg';
import { CARD_WIDTH } from '@/lib/card/types';

const RING_SIZE = 600;

/** The run page's hero as a card: the ring on the run's effort colour, then the figure and its facts. */
export function renderRun(facts: PrintFacts): CardDrawing {
    const tone = PRINT_TONES[facts.tone];
    const paint = onGround(tone);
    const box = { x: 0, y: 0, width: CARD_WIDTH, height: CARD_HEIGHT };
    const foot = summary(facts, paint);

    return cardDoc(
        box,
        rect(box.x, box.y, box.width, box.height, { fill: tone.ground }) +
            header(facts, facts.date, paint) +
            ring(
                facts,
                CARD_WIDTH / 2,
                (HEADER_Y + foot.top) / 2,
                RING_SIZE,
                tone.accent,
                tone.ink,
            ) +
            foot.svg,
    );
}
