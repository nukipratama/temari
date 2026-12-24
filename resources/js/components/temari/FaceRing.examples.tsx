import type { HeroTone } from '@/lib/effort';

import FaceRing, { type RingPart } from '@/components/temari/FaceRing';
import { type CatalogueEntry } from '@/lib/catalogue';
import { HR_ZONES, HR_ZONE_COLORS } from '@/lib/chartTokens';
import { cn } from '@/lib/cn';
import { EFFORT_BLOCK_CLASS } from '@/lib/effort';

const SHARES = { Z1: 32, Z2: 41, Z3: 18, Z4: 8.6, Z5: 0.4 };

const ZONE_PARTS: readonly RingPart[] = HR_ZONES.map((zone) => ({
    name: zone,
    share: SHARES[zone],
    color: HR_ZONE_COLORS[zone],
}));

function OnBlock({
    tone,
    ring,
}: Readonly<{ tone: HeroTone; ring: 'dotted' | 'whole' | typeof ZONE_PARTS }>) {
    return (
        <div className={cn('w-fit rounded-md p-3', EFFORT_BLOCK_CLASS[tone])}>
            <FaceRing tone={tone} ring={ring} />
        </div>
    );
}

export default {
    name: 'FaceRing',
    description:
        'One ring around Temari for a page with no day to fill: dotted with nothing to show, whole once something is done, or split into colored parts. Lives inside EffortHero; decorative, so the numbers are always printed beside it.',
    usage: `<FaceRing tone="rest" ring={zoneParts} pose="easy" />`,
    states: [
        {
            name: 'parts',
            render: () => <OnBlock tone="rest" ring={ZONE_PARTS} />,
        },
        {
            name: 'nothing to show',
            render: () => <OnBlock tone="rest" ring="dotted" />,
        },
        {
            name: 'whole, on race day',
            render: () => <OnBlock tone="race" ring="whole" />,
        },
    ],
} satisfies CatalogueEntry;
