import TemariMascot from '@/components/temari/TemariMascot';
import FoldCard from '@/components/ui/FoldCard';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'FoldCard',
    description:
        'A soft card that is one row until tapped: a title, the one fact worth reading first, and the detail behind it. `findable` keeps the closed body reachable by find-in-page and by a claim that points into it.',
    usage: `<FoldCard title="vitals and zones" detail="average 148, max 151 bpm" findable>
    <VitalsCard detail={detail} summary={summary} />
</FoldCard>`,
    states: [
        {
            name: 'default',
            render: () => (
                <FoldCard title="map and weather" detail="27°C · Lake loop">
                    <p className="type-body">the detail</p>
                </FoldCard>
            ),
        },
        {
            name: 'earned',
            render: () => (
                <FoldCard
                    title="33 sec/km faster"
                    detail="than the same 5.0 km, 146 days ago"
                    tone="horizon"
                >
                    <p className="type-body">the detail</p>
                </FoldCard>
            ),
        },
        {
            name: "temari's line",
            render: () => (
                <FoldCard
                    title="done, and it stayed easy."
                    detail="what temari says"
                    mark={<TemariMascot pose="easy" size={44} />}
                    voice
                >
                    <p className="type-body">the full read</p>
                </FoldCard>
            ),
        },
    ],
} satisfies CatalogueEntry;
