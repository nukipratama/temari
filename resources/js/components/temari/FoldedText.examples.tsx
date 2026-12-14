import FoldedText, { FoldToggle } from '@/components/temari/FoldedText';
import { type CatalogueEntry } from '@/lib/catalogue';
import { renderBold } from '@/lib/richText';

const TEXT =
    'Keep it easy today, the legs are still carrying Thursday. The week is two runs deep and the load is above your normal. Hold your usual pace and drop to a walk if HR climbs early.';

export default {
    name: 'FoldedText',
    description:
        'Narration folded after its first sentences, with a read more that opens it in place. Text within the fold shows whole, with no toggle.',
    usage: `<FoldedText text={text} sentences={1} render={renderBold} className="narration" />`,
    states: [
        {
            name: 'folded',
            render: () => (
                <div className="max-w-[380px]">
                    <FoldedText
                        text={TEXT}
                        sentences={1}
                        render={renderBold}
                        className="narration"
                    />
                </div>
            ),
        },
        {
            name: 'within the fold',
            render: () => (
                <div className="max-w-[380px]">
                    <FoldedText
                        text="Keep it easy today."
                        sentences={1}
                        render={renderBold}
                        className="narration"
                    />
                </div>
            ),
        },
        {
            name: 'toggle, open',
            render: () => <FoldToggle expanded onClick={() => undefined} />,
        },
    ],
} satisfies CatalogueEntry;
