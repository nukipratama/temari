import { TEN_K_PACING } from '@/components/catalogue/fixtures';
import PacingSetter from '@/components/pacing/PacingSetter';
import { type CatalogueEntry } from '@/lib/catalogue';

function Setter({ position }: Readonly<{ position: number }>) {
    return (
        <div className="max-w-md">
            <PacingSetter
                position={position}
                byPosition={TEN_K_PACING}
                url="/race/0/pacing"
                only={['pacing', 'flash']}
            />
        </div>
    );
}

export default {
    name: 'PacingSetter',
    description:
        "Setter A: a slider from start slower through even to start faster in 0.5% steps, labelled with the spread, over the halves and every km's target pace. Dragging previews the server's splits for each position; save and cancel appear off the saved position, and nothing saves until save is pressed.",
    usage: `<PacingSetter position={pacing.position} byPosition={pacing.by_position} url={\`/race/\${race.id}/pacing\`} only={['pacing', 'flash']} />`,
    states: [
        {
            name: 'default, a 61:00 10K',
            render: () => <Setter position={-1} />,
        },
        {
            name: 'even',
            render: () => <Setter position={0} />,
        },
        {
            name: 'start faster, at the reach',
            render: () => <Setter position={6} />,
        },
    ],
} satisfies CatalogueEntry;
