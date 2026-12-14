import { useId, useState } from 'react';

import { FoldToggle } from '@/components/temari/FoldedText';

const SUMMARIES: ReadonlyArray<readonly [RegExp, string]> = [
    [
        /^temari reads your strava/i,
        'temari reads your Strava runs, and only you can see them.',
    ],
    [
        /^to write those notes/i,
        'your run stats go to a third-party AI service, and neither it nor temari trains on them.',
    ],
    [
        /^delete your account/i,
        'delete your account and your runs, cards and notes go with it.',
    ],
];

function summaryFor(point: string): string | null {
    return SUMMARIES.find(([opening]) => opening.test(point))?.[1] ?? null;
}

function SummarizedPoint({
    summary,
    point,
}: Readonly<{ summary: string; point: string }>) {
    const [open, setOpen] = useState(false);
    const pointId = useId();

    return (
        <>
            {summary}{' '}
            <FoldToggle
                expanded={open}
                onClick={() => setOpen((wasOpen) => !wasOpen)}
                more="learn more"
                less="less"
                controls={pointId}
                className="text-xs"
            />
            <span id={pointId} className="mt-1 block empty:hidden">
                {open && point}
            </span>
        </>
    );
}

export default function DataUseList({
    points,
}: Readonly<{ points: string[] }>) {
    return (
        <ul className="mt-3 flex list-disc flex-col gap-1.5 pl-4.5">
            {points.map((point) => {
                const summary = summaryFor(point);

                return (
                    <li
                        key={point}
                        className="text-xs leading-relaxed text-text-2"
                    >
                        {summary === null ? (
                            point
                        ) : (
                            <SummarizedPoint summary={summary} point={point} />
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
